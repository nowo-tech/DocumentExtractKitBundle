<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalCardMasker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function is_string;
use function max;
use function sprintf;

/**
 * Rewrites the card numbers of rows stored before 0.2 masked (0.2.1, ZNT-I1): the stored JSON and the line /
 * movement query rows, batched, each row only if it is still at the version read (safe while the application runs),
 * without raising the version. `--dry-run` counts only. A run prints the last id of each batch: `--after=<id>` starts
 * again from there (a second run over the same rows changes nothing). `--tenant` limits it to one tenant (default: every
 * tenant). Prints and logs counts only.
 */
#[AsCommand(name: 'nowo:document-extract:mask-cards', description: 'Rewrite card numbers stored by 0.1 masked (batched, resumable)')]
final class MaskCardsCommand extends Command
{
    /**
     * Collaborators.
     */
    public function __construct(private readonly DbalCardMasker $masker)
    {
        parent::__construct();
    }

    /**
     * Options.
     */
    protected function configure(): void
    {
        $this
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Rows per batch (1..' . DbalCardMasker::MAX_BATCH . ')', '200')
            ->addOption('max-batches', null, InputOption::VALUE_REQUIRED, 'Stop after this many batches (0: until the end)', '0')
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Start after this extraction id (resume)')
            ->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Only this tenant (default: every tenant)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count the rows that would be rewritten; write nothing');
    }

    /**
     * Runs the batches.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $after  = self::after($input->getOption('after'));
            $tenant = is_string($t = $input->getOption('tenant')) && $t !== '' ? new TenantId($t) : null;
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::INVALID;
        }
        $size    = max(1, ConsoleValue::int($input->getOption('batch')));
        $limit   = max(0, ConsoleValue::int($input->getOption('max-batches')));
        $dryRun  = $input->getOption('dry-run') === true;
        $totals  = ['scanned' => 0, 'masked' => 0, 'unchanged' => 0, 'skipped' => 0, 'unreadable' => 0];
        $batches = 0;
        do {
            $counts = $this->masker->batch($size, $after, $tenant, $dryRun);
            foreach ($totals as $key => $value) {
                $totals[$key] = $value + $counts[$key];
            }
            $after = $counts['last'] ?? $after;
            ++$batches;
            if ($counts['last'] !== null) {
                $output->writeln(sprintf('Batch %d: %d row(s), %d masked; resume with --after=%s', $batches, $counts['scanned'], $counts['masked'], $counts['last']), OutputInterface::VERBOSITY_VERBOSE);
            }
        } while ($counts['scanned'] === $size && ($limit === 0 || $batches < $limit));

        $output->writeln(sprintf(
            '%s %d row(s): %d %s, %d already masked, %d changed meanwhile (skipped), %d unreadable.%s',
            $dryRun ? 'Dry run over' : 'Scanned',
            $totals['scanned'],
            $totals['masked'],
            $dryRun ? 'to rewrite' : 'rewritten',
            $totals['unchanged'],
            $totals['skipped'],
            $totals['unreadable'],
            $counts['scanned'] === $size && $after !== null ? ' Stopped at --max-batches: resume with --after=' . $after : '',
        ));

        return Command::SUCCESS;
    }

    /**
     * The `--after` id, or null.
     *
     * @throws InvalidArgumentException
     */
    private static function after(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        return DocumentId::isValid($value) ? $value : throw new InvalidArgumentException('--after must be an extraction id.');
    }
}
