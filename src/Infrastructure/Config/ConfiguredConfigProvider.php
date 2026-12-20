<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Config;

use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractKitConfigProviderInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\OpenAiCompatibleSettingsInterface;
use SensitiveParameter;

/**
 * The default settings provider: the bundle configuration, the same for every tenant. A multi-tenant host aliases
 * `settings_provider` to its own (per-organisation limits, retention, CSV dialect, keys).
 */
final readonly class ConfiguredConfigProvider implements DocumentExtractKitConfigProviderInterface, OpenAiCompatibleSettingsInterface
{
    /**
     * @param array<string, int> $dataRetentionDays final status (`approved`, `rejected`, `failed`) => days (0 = kept)
     */
    public function __construct(
        private int $remoteDailyCalls = 0,
        private int $remoteDailyPages = 0,
        private int $maxPages = 20,
        private int $maxBytes = 20971520,
        private int $retentionDays = 90,
        private int $pendingRetentionDays = 180,
        private string $anthropicModel = 'claude-haiku-5-5',
        #[SensitiveParameter]
        private ?string $anthropicApiKey = null,
        private array $dataRetentionDays = [],
        private float $acceptConfidence = 0.85,
        private string $csvDelimiter = ',',
        private string $csvDecimal = '.',
        private ?string $openAiCompatibleModel = null,
        #[SensitiveParameter]
        private ?string $openAiCompatibleApiKey = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function remoteDailyCalls(TenantId $tenant): int
    {
        return $this->remoteDailyCalls;
    }

    /**
     * {@inheritDoc}
     */
    public function remoteDailyPages(TenantId $tenant): int
    {
        return $this->remoteDailyPages;
    }

    /**
     * {@inheritDoc}
     */
    public function maxPages(TenantId $tenant): int
    {
        return $this->maxPages;
    }

    /**
     * {@inheritDoc}
     */
    public function maxBytes(TenantId $tenant): int
    {
        return $this->maxBytes;
    }

    /**
     * {@inheritDoc}
     */
    public function retentionDays(TenantId $tenant): int
    {
        return $this->retentionDays;
    }

    /**
     * {@inheritDoc}
     */
    public function pendingRetentionDays(TenantId $tenant): int
    {
        return $this->pendingRetentionDays;
    }

    /**
     * {@inheritDoc}
     */
    public function dataRetentionDays(TenantId $tenant, string $documentType, ExtractionStatus $status): int
    {
        return $this->dataRetentionDays[$status->value] ?? 0;
    }

    /**
     * {@inheritDoc}
     */
    public function acceptConfidence(TenantId $tenant): float
    {
        return $this->acceptConfidence;
    }

    /**
     * {@inheritDoc}
     */
    public function csvDelimiter(TenantId $tenant): string
    {
        return $this->csvDelimiter;
    }

    /**
     * {@inheritDoc}
     */
    public function csvDecimal(TenantId $tenant): string
    {
        return $this->csvDecimal;
    }

    /**
     * {@inheritDoc}
     */
    public function anthropicModel(TenantId $tenant): string
    {
        return $this->anthropicModel;
    }

    /**
     * {@inheritDoc}
     */
    public function anthropicApiKey(TenantId $tenant): ?string
    {
        return $this->anthropicApiKey;
    }

    /**
     * {@inheritDoc}
     */
    public function openAiCompatibleModel(TenantId $tenant): ?string
    {
        return $this->openAiCompatibleModel;
    }

    /**
     * {@inheritDoc}
     */
    public function openAiCompatibleApiKey(TenantId $tenant): ?string
    {
        return $this->openAiCompatibleApiKey;
    }
}
