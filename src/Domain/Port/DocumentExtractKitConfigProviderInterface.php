<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

/**
 * The bundle's runtime settings (REQ-RUNTIME-004): answered from the bundle configuration (`.env`) by default, or from
 * the database through nowo-tech/runtime-setting-contract when the host opts in per setting; a host may alias its own.
 * Asked on every use, never cached across requests. The bundle clamps every answer (see
 * {@see \Nowo\DocumentExtractKitBundle\Application\Settings}); a provider is never trusted.
 *
 * Env-only settings (the remote kill switch, binary paths, the storage directory) are not part of this port.
 */
interface DocumentExtractKitConfigProviderInterface
{
    /**
     * Remote calls a tenant may make per day (0 = none).
     */
    public function remoteDailyCalls(): int;

    /**
     * Pages a tenant may send to remote engines per day.
     */
    public function remoteDailyPages(): int;

    /**
     * Most pages of one document (intake refuses longer ones).
     */
    public function maxPages(): int;

    /**
     * Largest upload in bytes.
     */
    public function maxBytes(): int;

    /**
     * Days a source file is kept after the review decision.
     */
    public function retentionDays(): int;

    /**
     * Model id of the Anthropic engine (`claude-haiku-5-5`).
     */
    public function anthropicModel(): string;

    /**
     * API key of the Anthropic engine (secret; null = not configured). Never cached, never logged.
     */
    public function anthropicApiKey(): ?string;
}
