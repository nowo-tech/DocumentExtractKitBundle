<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Application\EngineRegistry;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\HeifConverter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function implode;
use function is_executable;
use function is_file;

/**
 * Lists the engines in cascade order with their kind, availability, region and retention, whether remote engines are
 * switched on, and the external programs (pdfinfo, pdftotext, pdftoppm, tesseract, prlimit) with whether each is an
 * executable file. With `--check` it is a health check: exit 1 when a needed program is missing (prlimit only counts
 * while `engines.memory_limit` is set, remote engines or the HEIC converter are on, pdfseparate and pdfunite only while
 * remote engines are on, heif-info and heif-convert only while `engines.heic` is on) or when the libheif version is
 * below `engines.heic.min_libheif`.
 */
#[AsCommand(name: 'nowo:document-extract:engines', description: 'List the extraction engines in cascade order and check the external programs')]
final class EnginesCommand extends Command
{
    /** What each external program is needed for, and what happens without it. */
    private const PURPOSES = [
        'pdfinfo'      => 'PDF page count at intake (missing: every PDF is refused, pdf_inspector_missing)',
        'pdfseparate'  => 'cuts a PDF to its counted pages before a remote call (missing: no PDF reaches a remote engine)',
        'pdfunite'     => 'joins the cut pages before a remote call (missing: no PDF reaches a remote engine)',
        'pdftotext'    => 'text layer of PDFs (missing: the pdf_text engine is unavailable)',
        'pdftoppm'     => 'renders PDF pages for OCR and the local vision model (missing: no OCR of PDFs, no PDF reaches the local vision model)',
        'tesseract'    => 'OCR of images and scanned PDFs (missing: the tesseract engine is unavailable)',
        'prlimit'      => 'applies engines.memory_limit and the size cap of the PDF copy; confines the HEIC converter (missing: programs run uncapped, a warning is logged; no HEIC conversion)',
        'heif-info'    => 'reads the size of HEIC / HEIF images before conversion (missing: HEIC uploads fail with converter)',
        'heif-convert' => 'converts HEIC / HEIF images to PNG before OCR (missing: HEIC uploads fail with converter)',
    ];

    /**
     * Collaborators.
     *
     * @param array<string, string> $tools external program name => configured path
     * @param int $memoryLimit `engines.memory_limit` (0, remote engines and the HEIC converter off: prlimit is not
     *                         needed)
     * @param HeifConverter|null $heic the bundle's HEIC converter when `engines.heic` is on (its libheif version is
     *                                 reported and checked against `engines.heic.min_libheif`)
     */
    public function __construct(
        private readonly EngineRegistry $engines,
        private readonly Settings $settings,
        private readonly ?string $defaultTenant = TenantId::DEFAULT,
        private readonly array $tools = [],
        private readonly int $memoryLimit = 0,
        private readonly ?HeifConverter $heic = null,
    ) {
        parent::__construct();
    }

    /**
     * Options.
     */
    protected function configure(): void
    {
        $this->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Tenant whose engine metadata to show' . ($this->defaultTenant === null ? ' (required)' : ''), $this->defaultTenant);
        $this->addOption('check', null, InputOption::VALUE_NONE, 'Health check: exit 1 when a needed external program is missing');
    }

    /**
     * Prints the table.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $tenant = TenantOption::of($input, $this->defaultTenant);
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::INVALID;
        }
        $table = new Table($output);
        $table->setHeaders(['Engine', 'Kind', 'Available', 'Host-metered', 'Region', 'Retention']);
        foreach ($this->engines->all() as $engine) {
            $table->addRow([$engine->name(), $engine->kind()->value, $engine->isAvailable($tenant) ? 'yes' : 'no', $engine->meteredByHost() ? 'yes' : 'no', $engine->region($tenant) ?? '—', $engine->retention($tenant) ?? '—']);
        }
        $table->render();
        $output->writeln('Remote engines: ' . ($this->settings->remoteEnabled ? 'enabled (per-tenant opt-in and caps apply)' : 'disabled (remote.enabled)'));

        $missing = [];
        $tools   = new Table($output);
        $tools->setHeaders(['Program', 'Path', 'Executable', 'Needed for']);
        foreach ($this->tools as $name => $path) {
            $found  = is_file($path) && is_executable($path);
            $needed = match ($name) {
                'prlimit'                 => $this->memoryLimit > 0 || $this->settings->remoteEnabled || $this->heic instanceof HeifConverter,
                'pdfseparate', 'pdfunite' => $this->settings->remoteEnabled,
                default                   => true,
            };
            if (!$found && $needed) {
                $missing[] = $name;
            }
            $tools->addRow([$name, $path, $found ? 'yes' : ($needed ? 'NO' : 'no (not needed)'), self::PURPOSES[$name] ?? '—']);
        }
        $tools->render();
        $output->writeln($missing === [] ? 'External programs: all found.' : 'External programs missing: ' . implode(', ', $missing) . '.');
        if ($this->heic instanceof HeifConverter) {
            $version = $this->heic->version();
            $output->writeln('libheif: ' . ($version ?? 'unknown') . ($this->heic->meetsMinimum($version) ? ' (allowed)' : ' (below engines.heic.min_libheif: HEIC conversion is off)'));
            if (!$this->heic->meetsMinimum($version)) {
                $missing[] = 'libheif';
            }
        }

        return $missing !== [] && $input->getOption('check') === true ? Command::FAILURE : Command::SUCCESS;
    }
}
