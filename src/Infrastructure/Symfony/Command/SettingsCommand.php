<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Application\SettingsCatalog;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints the settings catalogue (REQ-RUNTIME-004 rule 5) with the effective values; secrets show only whether they
 * are set.
 */
#[AsCommand(name: 'nowo:document-extract:settings', description: 'List the bundle settings and their effective values')]
final class SettingsCommand extends Command
{
    /**
     * Collaborators.
     */
    public function __construct(private readonly Settings $settings, private readonly ?string $defaultTenant = TenantId::DEFAULT)
    {
        parent::__construct();
    }

    /**
     * Options.
     */
    protected function configure(): void
    {
        $this->addOption('tenant', null, InputOption::VALUE_REQUIRED, 'Tenant whose effective values to show' . ($this->defaultTenant === null ? ' (required)' : ''), $this->defaultTenant);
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
        $options   = $this->settings->exportOptions($tenant);
        $effective = [
            'remote_daily_calls'        => (string) $this->settings->remoteDailyCalls($tenant),
            'remote_daily_pages'        => (string) $this->settings->remoteDailyPages($tenant),
            'max_pages'                 => (string) $this->settings->maxPages($tenant),
            'max_bytes'                 => (string) $this->settings->maxBytes($tenant),
            'retention_days'            => (string) $this->settings->retentionDays($tenant),
            'pending_retention_days'    => (string) $this->settings->pendingRetentionDays($tenant),
            'accept_confidence'         => (string) $this->settings->acceptConfidence($tenant),
            'csv_delimiter'             => $options->delimiter === "\t" ? 'tab' : $options->delimiter,
            'csv_decimal'               => $options->decimal,
            'anthropic_model'           => $this->settings->anthropicModel($tenant),
            'anthropic_api_key'         => $this->settings->anthropicApiKey($tenant) === null ? '(not set)' : '(set)',
            'openai_compatible_model'   => $this->settings->openAiCompatibleModel($tenant) ?? '(not set)',
            'openai_compatible_api_key' => $this->settings->openAiCompatibleApiKey($tenant) === null ? '(not set)' : '(set)',
            'remote_enabled'            => $this->settings->remoteEnabled ? 'true' : 'false',
        ];
        $table = new Table($output);
        $table->setHeaders(['Setting', 'Type', 'Default', 'Secret', 'Env-only', 'Effective']);
        foreach (SettingsCatalog::settings() as $name => $setting) {
            $table->addRow([$name, $setting['type'], $setting['default'], $setting['secret'] ? 'yes' : 'no', $setting['env_only'] ? 'yes' : 'no', $effective[$name] ?? '—']);
        }
        $table->render();

        return Command::SUCCESS;
    }
}
