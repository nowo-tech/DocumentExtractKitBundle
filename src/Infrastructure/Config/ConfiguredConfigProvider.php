<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Config;

use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractKitConfigProviderInterface;

/**
 * The default settings provider: the bundle configuration (`%env()%` values resolved by the container at runtime).
 */
final readonly class ConfiguredConfigProvider implements DocumentExtractKitConfigProviderInterface
{
    /**
     * Configured values.
     */
    public function __construct(
        private int $remoteDailyCalls = 0,
        private int $remoteDailyPages = 0,
        private int $maxPages = 20,
        private int $maxBytes = 20971520,
        private int $retentionDays = 90,
        private string $anthropicModel = 'claude-haiku-5-5',
        #[\SensitiveParameter]
        private ?string $anthropicApiKey = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function remoteDailyCalls(): int
    {
        return $this->remoteDailyCalls;
    }

    /**
     * {@inheritDoc}
     */
    public function remoteDailyPages(): int
    {
        return $this->remoteDailyPages;
    }

    /**
     * {@inheritDoc}
     */
    public function maxPages(): int
    {
        return $this->maxPages;
    }

    /**
     * {@inheritDoc}
     */
    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    /**
     * {@inheritDoc}
     */
    public function retentionDays(): int
    {
        return $this->retentionDays;
    }

    /**
     * {@inheritDoc}
     */
    public function anthropicModel(): string
    {
        return $this->anthropicModel;
    }

    /**
     * {@inheritDoc}
     */
    public function anthropicApiKey(): ?string
    {
        return $this->anthropicApiKey;
    }
}
