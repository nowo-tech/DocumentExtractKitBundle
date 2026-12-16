<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractKitConfigProviderInterface;
use Throwable;

use function max;
use function min;
use function preg_match;
use function trim;

/**
 * The settings the application layer uses, asked from the provider port on every call and clamped here (a provider
 * is never trusted, REQ-RUNTIME-004 rule 9). Holds no value between calls (FrankenPHP worker mode). Env-only switches
 * come from the bundle configuration and are fixed for the container's life.
 */
final readonly class Settings
{
    /** Bounds of each runtime setting: [min, max, fallback]. */
    public const BOUNDS = [
        'remote_daily_calls' => [0, 100000, 0],
        'remote_daily_pages' => [0, 1000000, 0],
        'max_pages'          => [1, 500, 20],
        'max_bytes'          => [1024, 104857600, 20971520],
        'retention_days'     => [1, 3650, 90],
    ];

    /** Default model of the Anthropic engine. */
    public const DEFAULT_MODEL = 'claude-haiku-5-5';

    /**
     * @param bool $remoteEnabled env-only kill switch of every remote engine
     * @param float $acceptConfidence confidence at which the cascade stops trying engines
     * @param int $maxAttempts pipeline attempts before a document fails
     * @param int $retryDelay seconds before a transient failure is retried
     * @param int $remoteMaxPages most pages one remote call may carry
     */
    public function __construct(
        private DocumentExtractKitConfigProviderInterface $provider,
        public bool $remoteEnabled = false,
        public float $acceptConfidence = 0.85,
        public int $maxAttempts = 3,
        public int $retryDelay = 300,
        public int $remoteMaxPages = 20,
    ) {
    }

    /**
     * Remote calls per tenant and day (0 when the provider fails: fail closed).
     */
    public function remoteDailyCalls(): int
    {
        return $this->int('remote_daily_calls', fn (): int => $this->provider->remoteDailyCalls(), failClosed: true);
    }

    /**
     * Remote pages per tenant and day (0 when the provider fails).
     */
    public function remoteDailyPages(): int
    {
        return $this->int('remote_daily_pages', fn (): int => $this->provider->remoteDailyPages(), failClosed: true);
    }

    /**
     * Most pages of a document.
     */
    public function maxPages(): int
    {
        return $this->int('max_pages', fn (): int => $this->provider->maxPages());
    }

    /**
     * Largest upload.
     */
    public function maxBytes(): int
    {
        return $this->int('max_bytes', fn (): int => $this->provider->maxBytes());
    }

    /**
     * Days a source file is kept after the decision (the documented default when the provider fails: retention never
     * shrinks by accident).
     */
    public function retentionDays(): int
    {
        return $this->int('retention_days', fn (): int => $this->provider->retentionDays());
    }

    /**
     * The model id of the Anthropic engine (the default when the answer is not a plausible model id).
     */
    public function anthropicModel(): string
    {
        try {
            $model = $this->provider->anthropicModel();
        } catch (Throwable) {
            return self::DEFAULT_MODEL;
        }

        return preg_match('/\A[a-z0-9][a-z0-9.-]{2,63}\z/D', $model) === 1 ? $model : self::DEFAULT_MODEL;
    }

    /**
     * The Anthropic API key, or null (unset, empty or unreadable). Secret: never stored, never logged.
     */
    public function anthropicApiKey(): ?string
    {
        try {
            $key = $this->provider->anthropicApiKey();
        } catch (Throwable) {
            return null;
        }
        $key = $key === null ? '' : trim($key);

        return $key === '' || preg_match('/[\x00-\x20\x7F]/', $key) === 1 ? null : $key;
    }

    /**
     * Clamped integer setting.
     *
     * @param callable(): int $read
     */
    private function int(string $name, callable $read, bool $failClosed = false): int
    {
        [$min, $max, $fallback] = self::BOUNDS[$name];
        try {
            $value = $read();
        } catch (Throwable) {
            return $failClosed ? 0 : $fallback;
        }

        return max($min, min($max, $value));
    }
}
