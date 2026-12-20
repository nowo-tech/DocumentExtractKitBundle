<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

/**
 * Every env-style setting of the bundle (REQ-RUNTIME-004 rule 5), for a host's settings screen or seeding: key, type,
 * default, whether it is secret, whether it is env-only (never read from the database) and the configuration path.
 * docs/CONFIGURATION.md has the same table.
 */
final class SettingsCatalog
{
    /**
     * The catalogue by setting name.
     *
     * @return array<string, array{type: string, default: string, secret: bool, env_only: bool, path: string}>
     */
    public static function settings(): array
    {
        return [
            'remote_daily_calls'              => ['type' => 'int', 'default' => '0', 'secret' => false, 'env_only' => false, 'path' => 'remote.daily_calls'],
            'remote_daily_pages'              => ['type' => 'int', 'default' => '0', 'secret' => false, 'env_only' => false, 'path' => 'remote.daily_pages'],
            'max_pages'                       => ['type' => 'int', 'default' => '20', 'secret' => false, 'env_only' => false, 'path' => 'intake.max_pages'],
            'max_bytes'                       => ['type' => 'int', 'default' => '20971520', 'secret' => false, 'env_only' => false, 'path' => 'intake.max_bytes'],
            'retention_days'                  => ['type' => 'int', 'default' => '90', 'secret' => false, 'env_only' => false, 'path' => 'retention.days'],
            'pending_retention_days'          => ['type' => 'int', 'default' => '180', 'secret' => false, 'env_only' => false, 'path' => 'retention.pending_days'],
            'accept_confidence'               => ['type' => 'float', 'default' => '0.85', 'secret' => false, 'env_only' => false, 'path' => 'routing.accept_confidence'],
            'csv_delimiter'                   => ['type' => 'string', 'default' => ',', 'secret' => false, 'env_only' => false, 'path' => 'export.csv_delimiter'],
            'csv_decimal'                     => ['type' => 'string', 'default' => '.', 'secret' => false, 'env_only' => false, 'path' => 'export.csv_decimal'],
            'data_retention_days'             => ['type' => 'int', 'default' => '0 (approved), 90 (rejected, failed)', 'secret' => false, 'env_only' => false, 'path' => 'retention.data_days'],
            'anthropic_model'                 => ['type' => 'string', 'default' => Settings::DEFAULT_MODEL, 'secret' => false, 'env_only' => false, 'path' => 'engines.anthropic.model'],
            'anthropic_api_key'               => ['type' => 'string', 'default' => '(none)', 'secret' => true, 'env_only' => false, 'path' => 'engines.anthropic.api_key'],
            'openai_compatible_model'         => ['type' => 'string', 'default' => '(none)', 'secret' => false, 'env_only' => false, 'path' => 'engines.openai_compatible.model'],
            'openai_compatible_api_key'       => ['type' => 'string', 'default' => '(none)', 'secret' => true, 'env_only' => false, 'path' => 'engines.openai_compatible.api_key'],
            'remote_enabled'                  => ['type' => 'bool', 'default' => 'false', 'secret' => false, 'env_only' => true, 'path' => 'remote.enabled'],
            'anthropic_base_url'              => ['type' => 'string', 'default' => 'https://api.anthropic.com', 'secret' => false, 'env_only' => true, 'path' => 'engines.anthropic.base_url'],
            'openai_compatible_base_url'      => ['type' => 'string', 'default' => '(none)', 'secret' => false, 'env_only' => true, 'path' => 'engines.openai_compatible.base_url'],
            'openai_compatible_allow_private' => ['type' => 'bool', 'default' => 'false', 'secret' => false, 'env_only' => true, 'path' => 'engines.openai_compatible.allow_private'],
            'openai_compatible_allow_http'    => ['type' => 'bool', 'default' => 'false', 'secret' => false, 'env_only' => true, 'path' => 'engines.openai_compatible.allow_http'],
            'storage_directory'               => ['type' => 'string', 'default' => '%kernel.project_dir%/var/document-extract', 'secret' => false, 'env_only' => true, 'path' => 'storage.directory'],
            'scanner_dsn'                     => ['type' => 'string', 'default' => 'unix:///run/clamav/clamd.ctl', 'secret' => false, 'env_only' => true, 'path' => 'scanner.clamd.dsn'],
            'pdftotext_binary'                => ['type' => 'string', 'default' => '/usr/bin/pdftotext', 'secret' => false, 'env_only' => true, 'path' => 'engines.pdf_text.binary'],
            'tesseract_binary'                => ['type' => 'string', 'default' => '/usr/bin/tesseract', 'secret' => false, 'env_only' => true, 'path' => 'engines.tesseract.binary'],
        ];
    }
}
