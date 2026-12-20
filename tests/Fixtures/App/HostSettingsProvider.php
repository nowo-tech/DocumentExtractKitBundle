<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Fixtures\App;

use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractKitConfigProviderInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\OpenAiCompatibleSettingsInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Config\ConfiguredConfigProvider;

/**
 * A host `settings_provider` (service `test.host_settings`) that also answers the local vision model settings per
 * tenant from public values a test changes between requests, like a key rotated in the host's own storage. The other
 * settings are the bundle defaults with remote calls allowed.
 */
final class HostSettingsProvider implements DocumentExtractKitConfigProviderInterface, OpenAiCompatibleSettingsInterface
{
    /** @var array<string, string|null> tenant => API key */
    public array $keys = [];

    /** @var array<string, string> tenant => model */
    public array $models = [];

    private readonly ConfiguredConfigProvider $defaults;

    public function __construct()
    {
        $this->defaults = new ConfiguredConfigProvider(100, 1000);
    }

    public function remoteDailyCalls(TenantId $tenant): int
    {
        return $this->defaults->remoteDailyCalls($tenant);
    }

    public function remoteDailyPages(TenantId $tenant): int
    {
        return $this->defaults->remoteDailyPages($tenant);
    }

    public function maxPages(TenantId $tenant): int
    {
        return $this->defaults->maxPages($tenant);
    }

    public function maxBytes(TenantId $tenant): int
    {
        return $this->defaults->maxBytes($tenant);
    }

    public function retentionDays(TenantId $tenant): int
    {
        return $this->defaults->retentionDays($tenant);
    }

    public function pendingRetentionDays(TenantId $tenant): int
    {
        return $this->defaults->pendingRetentionDays($tenant);
    }

    public function dataRetentionDays(TenantId $tenant, string $documentType, ExtractionStatus $status): int
    {
        return $this->defaults->dataRetentionDays($tenant, $documentType, $status);
    }

    public function acceptConfidence(TenantId $tenant): float
    {
        return $this->defaults->acceptConfidence($tenant);
    }

    public function csvDelimiter(TenantId $tenant): string
    {
        return $this->defaults->csvDelimiter($tenant);
    }

    public function csvDecimal(TenantId $tenant): string
    {
        return $this->defaults->csvDecimal($tenant);
    }

    public function anthropicModel(TenantId $tenant): string
    {
        return $this->defaults->anthropicModel($tenant);
    }

    public function anthropicApiKey(TenantId $tenant): ?string
    {
        return null;
    }

    public function openAiCompatibleModel(TenantId $tenant): string
    {
        return $this->models[$tenant->value] ?? 'local-vision';
    }

    public function openAiCompatibleApiKey(TenantId $tenant): ?string
    {
        return $this->keys[$tenant->value] ?? null;
    }
}
