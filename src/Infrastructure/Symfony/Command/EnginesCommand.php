<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command;

use Nowo\DocumentExtractKitBundle\Application\EngineRegistry;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Lists the engines in cascade order with their kind, availability, region and retention, and whether remote engines
 * are switched on.
 */
#[AsCommand(name: 'nowo:document-extract:engines', description: 'List the extraction engines in cascade order')]
final class EnginesCommand extends Command
{
    /**
     * Collaborators.
     */
    public function __construct(private readonly EngineRegistry $engines, private readonly Settings $settings)
    {
        parent::__construct();
    }

    /**
     * Prints the table.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $table = new Table($output);
        $table->setHeaders(['Engine', 'Kind', 'Available', 'Region', 'Retention']);
        foreach ($this->engines->all() as $engine) {
            $table->addRow([$engine->name(), $engine->kind()->value, $engine->isAvailable() ? 'yes' : 'no', $engine->region() ?? '—', $engine->retention() ?? '—']);
        }
        $table->render();
        $output->writeln('Remote engines: ' . ($this->settings->remoteEnabled ? 'enabled (per-tenant opt-in and caps apply)' : 'disabled (remote.enabled)'));

        return Command::SUCCESS;
    }
}
