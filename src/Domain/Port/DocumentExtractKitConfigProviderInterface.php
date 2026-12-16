<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * The bundle's per-tenant settings (REQ-RUNTIME-004): answered from the bundle configuration (`.env`) by default,
 * from the database through nowo-tech/runtime-setting-contract when the host opts in per setting (instance-wide
 * values), or from a host provider that reads per-organisation settings (`settings_provider`). Asked on every use,
 * never cached across requests. The bundle clamps every answer (see
 * {@see Settings}); a provider is never trusted.
 *
 * Env-only settings (the remote kill switch, binary paths, the storage directory, DSNs) are not part of this port.
 */
interface DocumentExtractKitConfigProviderInterface
{
    /**
     * Remote calls the tenant may make per day (0 = none).
     */
    public function remoteDailyCalls(TenantId $tenant): int;

    /**
     * Pages the tenant may send to remote engines per day.
     */
    public function remoteDailyPages(TenantId $tenant): int;

    /**
     * Most pages of one document (intake refuses longer ones).
     */
    public function maxPages(TenantId $tenant): int;

    /**
     * Largest upload in bytes.
     */
    public function maxBytes(TenantId $tenant): int;

    /**
     * Days a source file is kept after the review decision (or the failure).
     */
    public function retentionDays(TenantId $tenant): int;

    /**
     * Days an extraction may wait for review: after that its source file and extracted data are purged and it ends
     * `failed` (`review_expired`).
     */
    public function pendingRetentionDays(TenantId $tenant): int;

    /**
     * Days the extracted data is kept after the decision, by document type and final status (0 = kept).
     */
    public function dataRetentionDays(TenantId $tenant, string $documentType, ExtractionStatus $status): int;

    /**
     * Confidence (0..1) at which the cascade stops trying engines.
     */
    public function acceptConfidence(TenantId $tenant): float;

    /**
     * CSV field delimiter of exports (`,`, `;`, `|` or a tab).
     */
    public function csvDelimiter(TenantId $tenant): string;

    /**
     * Decimal separator of CSV exports (`.` or `,`).
     */
    public function csvDecimal(TenantId $tenant): string;

    /**
     * Model id of the Anthropic engine.
     */
    public function anthropicModel(TenantId $tenant): string;

    /**
     * API key of the Anthropic engine (secret; null = not configured). Never cached, never logged.
     */
    public function anthropicApiKey(TenantId $tenant): ?string;
}
