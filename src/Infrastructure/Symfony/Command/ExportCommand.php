<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command;

use Nowo\DocumentExtractKitBundle\Application\ExportService;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExportRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function fclose;
use function fopen;

/**
 * Exports approved extractions of a type to a file or standard output.
 */
#[AsCommand(name: 'nowo:document-extract:export', description: 'Export approved extractions (json, csv)')]
final class ExportCommand extends Command
{
    /**
     * Collaborators.
     */
    public function __construct(private readonly ExportService $exports, private readonly string $defaultTenant = TenantId::DEFAULT)
    {
        parent::__construct();
    }

    /**
     * Arguments and options.
     */
    protected function configure(): void
    {
        $this
            ->addArgument('type', InputArgument::REQUIRED, 'Document type')
            ->addArgument('format', InputArgument::OPTIONAL, 'json or csv', 'json')
            ->addOption('table', null, InputOption::VALUE_REQUIRED, 'CSV table (header, lines, taxes, movements)', 'header')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Tenant id', $this->defaultTenant)
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Output file (default: standard output)');
    }

    /**
     * Writes the export.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = $input->getOption('output');
        $out  = @fopen(\is_string($path) && $path !== '' ? $path : 'php://stdout', 'wb');
        if ($out === false) {
            $output->writeln('<error>The output cannot be opened.</error>');

            return Command::FAILURE;
        }
        try {
            $this->exports->export(new TenantId((string) $input->getOption('tenant')), (string) $input->getArgument('type'), (string) $input->getArgument('format'), $out, (string) $input->getOption('table'));
        } catch (ExportRefusedException) {
            $output->writeln('<error>Unknown type, format or table.</error>');

            return Command::INVALID;
        } finally {
            fclose($out);
        }

        return Command::SUCCESS;
    }
}
