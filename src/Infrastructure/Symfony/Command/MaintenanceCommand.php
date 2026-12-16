<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command;

use Nowo\DocumentExtractKitBundle\Application\Maintenance;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Scheduled upkeep: purge source files past retention and re-queue waiting or stuck documents. Run it from cron or
 * the scheduler (for example hourly).
 */
#[AsCommand(name: 'nowo:document-extract:maintain', description: 'Purge source files past retention and re-queue waiting documents')]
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
            ->addOption('stalled-minutes', null, InputOption::VALUE_REQUIRED, 'Minutes after which a waiting or processing document is re-queued', '30')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Most documents per step', '500');
    }

    /**
     * Runs both steps.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit   = \max(1, (int) $input->getOption('limit'));
        $purged  = $this->maintenance->purgeSources($limit);
        $queued  = $this->maintenance->requeueStalled(\max(1, (int) $input->getOption('stalled-minutes')), $limit);
        $output->writeln(\sprintf('Purged %d source file(s); re-queued %d document(s).', $purged, $queued));

        return Command::SUCCESS;
    }
}
