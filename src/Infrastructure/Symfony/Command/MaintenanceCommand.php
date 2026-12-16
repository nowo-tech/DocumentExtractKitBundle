<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command;

use Nowo\DocumentExtractKitBundle\Application\Maintenance;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function sprintf;

/**
 * Scheduled upkeep: purge source files and extracted data past retention, re-queue waiting documents (due budget
 * deferrals, expired processing leases) and forget day-old retry keys. Run it from cron or the scheduler (hourly).
 */
#[AsCommand(name: 'nowo:document-extract:maintain', description: 'Purge files and data past retention, re-queue waiting documents')]
final class MaintenanceCommand extends Command
{
    /**
     * Collaborators.
     */
    public function __construct(private readonly Maintenance $maintenance)
    {
        parent::__construct();
    }

    /**
     * Options.
     */
    protected function configure(): void
    {
        $this
            ->addOption('stalled-minutes', null, InputOption::VALUE_REQUIRED, 'Minutes after which a queued document is queued again (processing documents use routing.processing_lease)', '30')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Most documents per step', '500');
    }

    /**
     * Runs both steps.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit  = max(1, ConsoleValue::int($input->getOption('limit')));
        $files  = $this->maintenance->purgeSources($limit);
        $data   = $this->maintenance->purgeData($limit);
        $queued = $this->maintenance->requeueStalled(max(1, ConsoleValue::int($input->getOption('stalled-minutes'))), $limit);
        $keys   = $this->maintenance->forgetIdempotencyKeys();
        $output->writeln(sprintf('Purged %d source file(s) and the data of %d document(s); re-queued %d document(s); forgot %d retry key(s).', $files, $data, $queued, $keys));

        return Command::SUCCESS;
    }
}
