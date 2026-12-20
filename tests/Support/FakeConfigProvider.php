<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\AutoApprovalSettingsInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractKitConfigProviderInterface;
use RuntimeException;

use function array_key_exists;

/**
 * {@see DocumentExtractKitConfigProviderInterface} and {@see AutoApprovalSettingsInterface} with public values
 * (per-tenant overrides of the API key, model and auto-approval threshold) and a switch that makes every method throw.
 */
final class FakeConfigProvider implements DocumentExtractKitConfigProviderInterface, AutoApprovalSettingsInterface
{
    public bool $fail = false;

    /** Lowest confidence of an automatic approval. */
    public float $autoApprovalMinConfidence = 0.98;

    /** @var array<string, float> tenant => auto-approval threshold */
    public array $autoApprovalThresholds = [];

    /** @var array<string, string|null> tenant => API key */
    public array $apiKeys = [];

    /** @var array<string, string> tenant => model */
    public array $models = [];

    /** @var array<string, int> `type:status` => days (else `$dataRetentionDays`) */
    public array $dataRetentionByType = [];

    public function __construct(
        public int $remoteDailyCalls = 100,
        public int $remoteDailyPages = 1000,
        public int $maxPages = 20,
        public int $maxBytes = 20971520,
        public int $retentionDays = 90,
        public int $pendingRetentionDays = 180,
        public int $dataRetentionDays = 0,
        public float $acceptConfidence = 0.85,
        public string $csvDelimiter = ',',
        public string $csvDecimal = '.',
        public string $anthropicModel = 'claude-haiku-5-5',
        public ?string $anthropicApiKey = null,
    ) {
    }

    public function remoteDailyCalls(TenantId $tenant): int
    {
        $this->check();

        return $this->remoteDailyCalls;
    }

    public function remoteDailyPages(TenantId $tenant): int
    {
        $this->check();

        return $this->remoteDailyPages;
    }

    public function maxPages(TenantId $tenant): int
    {
        $this->check();

        return $this->maxPages;
    }

    public function maxBytes(TenantId $tenant): int
    {
        $this->check();

        return $this->maxBytes;
    }

    public function retentionDays(TenantId $tenant): int
    {
        $this->check();

        return $this->retentionDays;
    }

    public function pendingRetentionDays(TenantId $tenant): int
    {
        $this->check();

        return $this->pendingRetentionDays;
    }

    public function dataRetentionDays(TenantId $tenant, string $documentType, ExtractionStatus $status): int
    {
        $this->check();

        return $this->dataRetentionByType[$documentType . ':' . $status->value] ?? $this->dataRetentionDays;
    }

    public function acceptConfidence(TenantId $tenant): float
    {
        $this->check();

        return $this->acceptConfidence;
    }

    public function csvDelimiter(TenantId $tenant): string
    {
        $this->check();

        return $this->csvDelimiter;
    }

    public function csvDecimal(TenantId $tenant): string
    {
        $this->check();

        return $this->csvDecimal;
    }

    public function anthropicModel(TenantId $tenant): string
    {
        $this->check();

        return $this->models[$tenant->value] ?? $this->anthropicModel;
    }

    public function anthropicApiKey(TenantId $tenant): ?string
    {
        $this->check();

        return array_key_exists($tenant->value, $this->apiKeys) ? $this->apiKeys[$tenant->value] : $this->anthropicApiKey;
    }

    public function autoApprovalMinConfidence(TenantId $tenant): float
    {
        $this->check();

        return $this->autoApprovalThresholds[$tenant->value] ?? $this->autoApprovalMinConfidence;
    }

    private function check(): void
    {
        if ($this->fail) {
            throw new RuntimeException('Provider down.');
        }
    }
}
