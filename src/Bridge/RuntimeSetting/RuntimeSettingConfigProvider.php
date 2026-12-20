<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Bridge\RuntimeSetting;

use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractKitConfigProviderInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\OpenAiCompatibleSettingsInterface;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingDefinition;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingResolver;
use UnexpectedValueException;

use function is_int;
use function is_string;

/**
 * Settings served by nowo-tech/runtime-setting-contract (database or env per setting, REQ-RUNTIME-004): instance-wide
 * values, the same for every tenant. The settings it does not serve (data retention, accept confidence, CSV dialect)
 * come from the configured provider. A per-organisation host aliases `settings_provider` instead.
 */
final readonly class RuntimeSettingConfigProvider implements DocumentExtractKitConfigProviderInterface, OpenAiCompatibleSettingsInterface
{
    /**
     * @param array<string, RuntimeSettingDefinition> $definitions setting name => definition
     * @param DocumentExtractKitConfigProviderInterface $configured the configured values of the other settings
     */
    public function __construct(private RuntimeSettingResolver $resolver, private array $definitions, private DocumentExtractKitConfigProviderInterface $configured)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function remoteDailyCalls(TenantId $tenant): int
    {
        return $this->int('remote_daily_calls');
    }

    /**
     * {@inheritDoc}
     */
    public function remoteDailyPages(TenantId $tenant): int
    {
        return $this->int('remote_daily_pages');
    }

    /**
     * {@inheritDoc}
     */
    public function maxPages(TenantId $tenant): int
    {
        return $this->int('max_pages');
    }

    /**
     * {@inheritDoc}
     */
    public function maxBytes(TenantId $tenant): int
    {
        return $this->int('max_bytes');
    }

    /**
     * {@inheritDoc}
     */
    public function retentionDays(TenantId $tenant): int
    {
        return $this->int('retention_days');
    }

    /**
     * {@inheritDoc}
     */
    public function pendingRetentionDays(TenantId $tenant): int
    {
        return $this->int('pending_retention_days');
    }

    /**
     * {@inheritDoc}
     */
    public function dataRetentionDays(TenantId $tenant, string $documentType, ExtractionStatus $status): int
    {
        return $this->configured->dataRetentionDays($tenant, $documentType, $status);
    }

    /**
     * {@inheritDoc}
     */
    public function acceptConfidence(TenantId $tenant): float
    {
        return $this->configured->acceptConfidence($tenant);
    }

    /**
     * {@inheritDoc}
     */
    public function csvDelimiter(TenantId $tenant): string
    {
        return $this->configured->csvDelimiter($tenant);
    }

    /**
     * {@inheritDoc}
     */
    public function csvDecimal(TenantId $tenant): string
    {
        return $this->configured->csvDecimal($tenant);
    }

    /**
     * {@inheritDoc}
     */
    public function anthropicModel(TenantId $tenant): string
    {
        $value = $this->value('anthropic_model');

        return is_string($value) ? $value : throw new UnexpectedValueException('The setting anthropic_model is not a string.');
    }

    /**
     * {@inheritDoc}
     */
    public function anthropicApiKey(TenantId $tenant): ?string
    {
        $value = $this->value('anthropic_api_key');

        return is_string($value) ? $value : null;
    }

    /**
     * {@inheritDoc}
     */
    public function openAiCompatibleModel(TenantId $tenant): ?string
    {
        $value = $this->value('openai_compatible_model');

        return is_string($value) ? $value : null;
    }

    /**
     * {@inheritDoc}
     */
    public function openAiCompatibleApiKey(TenantId $tenant): ?string
    {
        $value = $this->value('openai_compatible_api_key');

        return is_string($value) ? $value : null;
    }

    /**
     * An integer setting.
     */
    private function int(string $name): int
    {
        $value = $this->value($name);

        return is_int($value) ? $value : throw new UnexpectedValueException('The setting ' . $name . ' is not an integer.');
    }

    /**
     * The resolved value of a setting.
     */
    private function value(string $name): string|int|float|bool|null
    {
        $definition = $this->definitions[$name] ?? throw new UnexpectedValueException('Unknown setting ' . $name . '.');

        return $this->resolver->get($definition);
    }
}
