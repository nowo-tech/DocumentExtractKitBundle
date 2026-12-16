<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Application\EngineRegistry;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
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
    public function __construct(private readonly EngineRegistry $engines, private readonly Settings $settings, private readonly ?string $defaultTenant = TenantId::DEFAULT)
    {
        parent::__construct();
    }

    /**
     * Options.
     */
    protected function configure(): void
    {
        $this->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Tenant whose engine metadata to show' . ($this->defaultTenant === null ? ' (required)' : ''), $this->defaultTenant);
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

        return Command::SUCCESS;
    }
}
