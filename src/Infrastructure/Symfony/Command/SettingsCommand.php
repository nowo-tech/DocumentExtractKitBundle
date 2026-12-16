<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command;

use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Application\SettingsCatalog;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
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
    public function __construct(private readonly Settings $settings)
    {
        parent::__construct();
    }

    /**
     * Prints the table.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $effective = [
            'remote_daily_calls' => (string) $this->settings->remoteDailyCalls(),
            'remote_daily_pages' => (string) $this->settings->remoteDailyPages(),
            'max_pages'          => (string) $this->settings->maxPages(),
            'max_bytes'          => (string) $this->settings->maxBytes(),
            'retention_days'     => (string) $this->settings->retentionDays(),
            'anthropic_model'    => $this->settings->anthropicModel(),
            'anthropic_api_key'  => $this->settings->anthropicApiKey() === null ? '(not set)' : '(set)',
            'remote_enabled'     => $this->settings->remoteEnabled ? 'true' : 'false',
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
