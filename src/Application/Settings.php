<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use DateInterval;
use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\AutoApprovalSettingsInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractKitConfigProviderInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExportOptions;
use Nowo\DocumentExtractKitBundle\Domain\Port\OpenAiCompatibleSettingsInterface;
use Throwable;

use function in_array;
use function is_finite;
use function max;
use function min;
use function preg_match;
use function round;
use function strlen;
use function trim;

/**
 * The settings the application layer uses: per-tenant values asked from the provider port on every call and clamped
 * here (a provider is never trusted, REQ-RUNTIME-004 rule 9), plus the env-only switches of the bundle configuration,
 * fixed for the container's life. Holds no value between calls (FrankenPHP worker mode).
 */
final readonly class Settings
{
    /** Bounds of each integer setting: [min, max, fallback]. */
    public const BOUNDS = [
        'remote_daily_calls'     => [0, 100000, 0],
        'remote_daily_pages'     => [0, 1000000, 0],
        'max_pages'              => [1, 500, 20],
        'max_bytes'              => [1024, 104857600, 20971520],
        'retention_days'         => [1, 3650, 90],
        'pending_retention_days' => [1, 3650, 180],
        'data_retention_days'    => [0, 36500, 0],
    ];

    /** Default model of the Anthropic engine. */
    public const DEFAULT_MODEL = 'claude-haiku-5-5';

    /** Default accept confidence. */
    public const DEFAULT_ACCEPT = 0.85;

    /** Lowest auto-approval threshold, enforced at build and on every runtime answer (Q-DX2-7). */
    public const AUTO_APPROVAL_FLOOR = 0.9;

    /** Default auto-approval threshold. */
    public const DEFAULT_AUTO_APPROVAL = 0.98;

    /** Hours an idempotency key is honoured. */
    public const IDEMPOTENCY_HOURS = 24;

    /**
     * @param bool $remoteEnabled env-only kill switch of every remote engine
     * @param int $maxAttempts pipeline attempts before a document fails
     * @param int $retryDelay seconds before a transient failure is retried
     * @param int $remoteMaxPages most pages one remote call may carry
     * @param int $processingLease seconds a claimed document belongs to its worker (≥ the sum of engine timeouts)
     * @param int $maxSubjects most host records linked to one document
     * @param bool $reuseDuplicates whether a same-file upload by the same uploader for the same records returns the
     *                              earlier extraction instead of a new one marked as a duplicate
     * @param OpenAiCompatibleSettingsInterface|null $engineSettings the bundle's own source of the local vision model
     *                                                               settings, asked when `$provider` does not answer them
     * @param bool $splitAccounts store each further account of a multi-account bank file as a sibling extraction
     *                            (`engines.norma43.split_accounts`, Q-DX2-6); false keeps the first account only and
     *                            warns `ACCOUNTS_IGNORED`
     * @param int $maxAccounts most accounts of one file; a file with more fails with `too_many_accounts`
     * @param float $autoApprovalMinConfidence `auto_approval.min_confidence`, the threshold when the settings provider
     *                                         does not implement {@see AutoApprovalSettingsInterface}
     */
    public function __construct(
        private DocumentExtractKitConfigProviderInterface $provider,
        public bool $remoteEnabled = false,
        public int $maxAttempts = 3,
        public int $retryDelay = 300,
        public int $remoteMaxPages = 20,
        public int $processingLease = 1800,
        public int $maxSubjects = 10,
        public bool $reuseDuplicates = false,
        private ?OpenAiCompatibleSettingsInterface $engineSettings = null,
        public bool $splitAccounts = true,
        public int $maxAccounts = 20,
        private float $autoApprovalMinConfidence = self::DEFAULT_AUTO_APPROVAL,
    ) {
    }

    /**
     * Remote calls per tenant and day (0 when the provider fails: fail closed).
     */
    public function remoteDailyCalls(TenantId $tenant): int
    {
        return $this->int('remote_daily_calls', fn (): int => $this->provider->remoteDailyCalls($tenant), failClosed: true);
    }

    /**
     * Remote pages per tenant and day (0 when the provider fails).
     */
    public function remoteDailyPages(TenantId $tenant): int
    {
        return $this->int('remote_daily_pages', fn (): int => $this->provider->remoteDailyPages($tenant), failClosed: true);
    }

    /**
     * Most pages of a document.
     */
    public function maxPages(TenantId $tenant): int
    {
        return $this->int('max_pages', fn (): int => $this->provider->maxPages($tenant));
    }

    /**
     * Largest upload.
     */
    public function maxBytes(TenantId $tenant): int
    {
        return $this->int('max_bytes', fn (): int => $this->provider->maxBytes($tenant));
    }

    /**
     * Days a source file is kept after the decision (the documented default when the provider fails: retention never
     * shrinks by accident).
     */
    public function retentionDays(TenantId $tenant): int
    {
        return $this->int('retention_days', fn (): int => $this->provider->retentionDays($tenant));
    }

    /**
     * Days an extraction may wait for review (180 when the provider fails).
     */
    public function pendingRetentionDays(TenantId $tenant): int
    {
        return $this->int('pending_retention_days', fn (): int => $this->provider->pendingRetentionDays($tenant));
    }

    /**
     * When an extraction that reached review at `$at` expires unreviewed (source file and data purged).
     */
    public function reviewExpiresAfter(TenantId $tenant, DateTimeImmutable $at): DateTimeImmutable
    {
        return $at->add(new DateInterval('P' . $this->pendingRetentionDays($tenant) . 'D'));
    }

    /**
     * Days the extracted data is kept after the decision (0 = kept; also when the provider fails).
     */
    public function dataRetentionDays(TenantId $tenant, string $documentType, ExtractionStatus $status): int
    {
        return $this->int('data_retention_days', fn (): int => $this->provider->dataRetentionDays($tenant, $documentType, $status));
    }

    /**
     * When the source file of a document decided (or failed) at `$at` is due for purge.
     */
    public function sourcePurgeAfter(TenantId $tenant, DateTimeImmutable $at): DateTimeImmutable
    {
        return $at->add(new DateInterval('P' . $this->retentionDays($tenant) . 'D'));
    }

    /**
     * When the extracted data of a document decided (or failed) at `$at` is due for purge, or null (kept).
     */
    public function dataPurgeAfter(TenantId $tenant, string $documentType, ExtractionStatus $status, DateTimeImmutable $at): ?DateTimeImmutable
    {
        $days = $this->dataRetentionDays($tenant, $documentType, $status);

        return $days === 0 ? null : $at->add(new DateInterval('P' . $days . 'D'));
    }

    /**
     * The accept confidence, 0..1 with 3 decimals (the default when the answer is unusable).
     */
    public function acceptConfidence(TenantId $tenant): float
    {
        try {
            $value = $this->provider->acceptConfidence($tenant);
        } catch (Throwable) {
            return self::DEFAULT_ACCEPT;
        }

        return is_finite($value) ? round(max(0.0, min(1.0, $value)), 3) : self::DEFAULT_ACCEPT;
    }

    /**
     * The confidence an automatic approval needs for the tenant, clamped to 0.90..1 with 3 decimals; null when the
     * settings provider fails or answers something that is not a finite number (auto-approval off for the document:
     * fail closed). Asked from the provider when it implements {@see AutoApprovalSettingsInterface}.
     */
    public function autoApprovalMinConfidence(TenantId $tenant): ?float
    {
        $value = $this->autoApprovalMinConfidence;
        if ($this->provider instanceof AutoApprovalSettingsInterface) {
            try {
                $value = $this->provider->autoApprovalMinConfidence($tenant);
            } catch (Throwable) {
                return null;
            }
        }

        return is_finite($value) ? round(max(self::AUTO_APPROVAL_FLOOR, min(1.0, $value)), 3) : null;
    }

    /**
     * The tenant's CSV dialect (`,` / `.` when the answer is unusable).
     */
    public function exportOptions(TenantId $tenant, bool $bom = false): ExportOptions
    {
        try {
            $delimiter = $this->provider->csvDelimiter($tenant);
            $decimal   = $this->provider->csvDecimal($tenant);
        } catch (Throwable) {
            return new ExportOptions(',', '.', $bom);
        }
        if (!in_array($delimiter, ExportOptions::DELIMITERS, true) || !in_array($decimal, ['.', ','], true) || $delimiter === $decimal) {
            return new ExportOptions(',', '.', $bom);
        }

        return new ExportOptions($delimiter, $decimal, $bom);
    }

    /**
     * The model id of the Anthropic engine (the default when the answer is not a plausible model id).
     */
    public function anthropicModel(TenantId $tenant): string
    {
        try {
            $model = $this->provider->anthropicModel($tenant);
        } catch (Throwable) {
            return self::DEFAULT_MODEL;
        }

        return preg_match('/\A[a-z0-9][a-z0-9.-]{2,63}\z/D', $model) === 1 ? $model : self::DEFAULT_MODEL;
    }

    /**
     * The Anthropic API key, or null (unset, empty or unreadable). Secret: never stored, never logged.
     */
    public function anthropicApiKey(TenantId $tenant): ?string
    {
        try {
            $key = $this->provider->anthropicApiKey($tenant);
        } catch (Throwable) {
            return null;
        }
        $key = $key === null ? '' : trim($key);

        return $key === '' || preg_match('/[\x00-\x20\x7F]/', $key) === 1 ? null : $key;
    }

    /**
     * The model id of the local vision model engine, or null (unset, unreadable or not a plausible model id: the
     * engine is then unavailable). Answered by the settings provider when it implements
     * {@see OpenAiCompatibleSettingsInterface}, else by the bundle's own source.
     */
    public function openAiCompatibleModel(TenantId $tenant): ?string
    {
        try {
            $model = $this->openAiCompatibleSource()?->openAiCompatibleModel($tenant);
        } catch (Throwable) {
            return null;
        }
        $model = $model === null ? '' : trim($model);

        return preg_match('#\A[A-Za-z0-9][A-Za-z0-9._:/@+-]{0,127}\z#D', $model) === 1 ? $model : null;
    }

    /**
     * The API key of the local vision model engine, or null (unset, empty, unreadable or not a single-line token of
     * at most 512 bytes). Secret: never stored, never logged.
     */
    public function openAiCompatibleApiKey(TenantId $tenant): ?string
    {
        try {
            $key = $this->openAiCompatibleSource()?->openAiCompatibleApiKey($tenant);
        } catch (Throwable) {
            return null;
        }
        $key = $key === null ? '' : trim($key);

        return $key === '' || strlen($key) > 512 || preg_match('/[\x00-\x20\x7F-\xFF]/', $key) === 1 ? null : $key;
    }

    /**
     * Who answers the local vision model settings.
     */
    private function openAiCompatibleSource(): ?OpenAiCompatibleSettingsInterface
    {
        return $this->provider instanceof OpenAiCompatibleSettingsInterface ? $this->provider : $this->engineSettings;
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
