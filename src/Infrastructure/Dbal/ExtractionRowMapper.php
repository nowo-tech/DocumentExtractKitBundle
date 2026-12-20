<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\SourceFile;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\PayloadCipherInterface;
use Nowo\DocumentExtractKitBundle\Domain\Support\PanMasker;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use UnexpectedValueException;

use function array_diff_key;
use function array_flip;
use function array_map;
use function in_array;
use function is_array;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function number_format;
use function round;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Converts between an {@see Extraction} and a row of the extraction table (subjects live in the link table and are
 * passed in). Dates are stored in UTC, confidences with 3 decimals. With a payload cipher, the four JSON columns
 * (payload, issues, field confidence, party candidates) are stored encrypted.
 */
final readonly class ExtractionRowMapper
{
    /** Stored date format. */
    public const DATE = 'Y-m-d H:i:s';

    /** The encrypted JSON columns. */
    public const SECRET_COLUMNS = ['payload', 'issues', 'field_confidence', 'party_matches'];

    /** Every column of the extraction table except the extracted data (metadata reads select only these). */
    public const METADATA_COLUMNS = ['id', 'tenant', 'document_type', 'status', 'version', 'source_ref', 'media_type', 'size_bytes', 'sha256', 'pages', 'uploaded_by', 'reviewed_by', 'engine', 'model', 'confidence', 'failure', 'attempts', 'duplicate_of', 'idempotency_key', 'request_fingerprint', 'split_group', 'split_part', 'decided_automatically', 'reopen_until', 'region', 'retention', 'remote_skipped', 'remote_retry_after', 'created_at', 'updated_at', 'reviewed_at', 'claimed_at', 'retry_after', 'source_purge_after', 'source_purged_at', 'data_purge_after', 'data_purged_at'];

    /** The column of each extracted-data field ({@see ExtractionStoreInterface::DATA_FIELDS}). */
    public const DATA_COLUMNS = ['payload' => 'payload', 'issues' => 'issues', 'fieldConfidence' => 'field_confidence', 'partyMatches' => 'party_matches'];

    /**
     * @param PayloadCipherInterface|null $cipher encryption at rest of the extracted data
     */
    public function __construct(private ?PayloadCipherInterface $cipher = null, private LoggerInterface $logger = new NullLogger())
    {
    }

    /**
     * Whether extracted data is encrypted at rest.
     */
    public function encrypts(): bool
    {
        return $this->cipher instanceof PayloadCipherInterface;
    }

    /**
     * The row of an extraction.
     *
     * @return array<string, int|string|null>
     */
    public function toRow(Extraction $e): array
    {
        $matches = [];
        foreach ($e->partyMatches as $role => $candidates) {
            $matches[$role] = array_map(static fn (PartyMatch $m): array => $m->toArray(), $candidates);
        }
        $row = [
            'id'            => $e->id->value,
            'tenant'        => $e->tenant->value,
            'document_type' => $e->documentType,
            'status'        => $e->status->value,
            'version'       => $e->version,
            'source_ref'    => $e->source->reference,
            'media_type'    => $e->source->mediaType,
            'size_bytes'    => $e->source->size,
            'sha256'        => $e->source->sha256,
            'pages'         => $e->source->pages,
            'uploaded_by'   => $e->uploadedBy->value,
            'reviewed_by'   => $e->reviewedBy?->value,
            'engine'        => $e->engine,
            'model'         => $e->model,
            'confidence'    => $e->confidence === null ? null : number_format($e->confidence, 3, '.', ''),
            // Card numbers never reach storage (Q-DX2-11), whatever wrote the extraction.
            'payload'               => $e->payload === [] ? null : self::json(PanMasker::payload($e->payload)),
            'issues'                => $e->issues === [] ? null : self::json(array_map(static fn (Issue $i): array => $i->toArray(), $e->issues)),
            'field_confidence'      => $e->fieldConfidence === [] ? null : self::json($e->fieldConfidence),
            'party_matches'         => $matches === [] ? null : self::json($matches),
            'failure'               => $e->failure,
            'attempts'              => $e->attempts,
            'duplicate_of'          => $e->duplicateOf?->value,
            'idempotency_key'       => $e->idempotencyKey,
            'request_fingerprint'   => $e->requestFingerprint,
            'split_group'           => $e->splitGroup?->value,
            'split_part'            => $e->splitPart,
            'decided_automatically' => $e->decidedAutomatically ? 1 : 0,
            'reopen_until'          => self::nullableDate($e->reopenUntil),
            'region'                => $e->region,
            'retention'             => $e->retention,
            'remote_skipped'        => $e->remoteSkipped,
            'remote_retry_after'    => self::nullableDate($e->remoteRetryAfter),
            'created_at'            => self::date($e->createdAt),
            'updated_at'            => self::date($e->updatedAt),
            'reviewed_at'           => self::nullableDate($e->reviewedAt),
            'claimed_at'            => self::nullableDate($e->claimedAt),
            'retry_after'           => self::nullableDate($e->retryAfter),
            'source_purge_after'    => self::nullableDate($e->sourcePurgeAfter),
            'source_purged_at'      => self::nullableDate($e->sourcePurgedAt),
            'data_purge_after'      => self::nullableDate($e->dataPurgeAfter),
            'data_purged_at'        => self::nullableDate($e->dataPurgedAt),
        ];
        if ($this->cipher instanceof PayloadCipherInterface) {
            foreach (self::SECRET_COLUMNS as $column) {
                $value        = $row[$column];
                $row[$column] = is_string($value) ? $this->cipher->encrypt($e->tenant, $e->id, $value) : null;
            }
        }

        return $row;
    }

    /**
     * The extraction of a row.
     *
     * @param array<string, mixed> $row
     * @param list<SubjectRef> $subjects the linked records
     * @param bool $metadataOnly leave the extracted data (the four JSON columns) unread and empty, never decrypted
     *
     * @throws UnexpectedValueException on a corrupt row
     */
    public function fromRow(array $row, array $subjects = [], bool $metadataOnly = false): Extraction
    {
        if ($metadataOnly) {
            $row = array_diff_key($row, array_flip(self::SECRET_COLUMNS));
        }
        $status = ExtractionStatus::tryFrom(self::str($row, 'status')) ?? throw new UnexpectedValueException('Corrupt extraction row.');
        $tenant = new TenantId(self::str($row, 'tenant'));
        $id     = new DocumentId(self::str($row, 'id'));
        $issues = [];
        foreach ($this->decode($tenant, $id, $row['issues'] ?? null) as $data) {
            $issue = is_array($data) ? Issue::fromArray($data) : null;
            if ($issue instanceof Issue) {
                $issues[] = $issue;
            }
        }
        $matches = [];
        foreach ($this->decode($tenant, $id, $row['party_matches'] ?? null) as $role => $candidates) {
            $list = [];
            foreach (is_array($candidates) ? $candidates : [] as $data) {
                $match = is_array($data) ? PartyMatch::fromArray($data) : null;
                if ($match instanceof PartyMatch) {
                    $list[] = $match;
                }
            }
            if ($list !== [] && is_string($role)) {
                $matches[$role] = $list;
            }
        }
        $confidence = [];
        foreach ($this->decode($tenant, $id, $row['field_confidence'] ?? null) as $field => $value) {
            if (is_string($field) && (is_float($value) || is_int($value))) {
                $confidence[$field] = (float) $value;
            }
        }
        $payload = [];
        foreach ($this->decode($tenant, $id, $row['payload'] ?? null) as $key => $value) {
            $payload[(string) $key] = $value;
        }
        // Rows written before 0.2 may hold a card number: it is masked on the way out too.
        $payload = PanMasker::payload($payload);

        return new Extraction(
            $id,
            $tenant,
            self::str($row, 'document_type'),
            $status,
            new SourceFile(self::str($row, 'source_ref'), self::str($row, 'media_type'), self::int($row, 'size_bytes'), self::str($row, 'sha256'), self::int($row, 'pages')),
            new ActorId(self::str($row, 'uploaded_by')),
            self::toDate(self::str($row, 'created_at')),
            self::toDate(self::str($row, 'updated_at')),
            self::int($row, 'version'),
            $subjects,
            self::nullable($row, 'engine'),
            self::nullable($row, 'model'),
            is_numeric($row['confidence'] ?? null) ? round((float) $row['confidence'], 3) : null,
            $payload,
            $issues,
            $confidence,
            $matches,
            ($by = self::nullable($row, 'reviewed_by')) === null ? null : new ActorId($by),
            self::optionalDate($row, 'reviewed_at'),
            self::nullable($row, 'failure'),
            self::int($row, 'attempts'),
            self::optionalDate($row, 'source_purged_at'),
            ($dup = self::nullable($row, 'duplicate_of')) === null ? null : new DocumentId($dup),
            self::nullable($row, 'idempotency_key'),
            self::optionalDate($row, 'claimed_at'),
            self::optionalDate($row, 'retry_after'),
            self::optionalDate($row, 'source_purge_after'),
            self::optionalDate($row, 'data_purge_after'),
            self::optionalDate($row, 'data_purged_at'),
            self::nullable($row, 'region'),
            self::nullable($row, 'retention'),
            self::nullable($row, 'remote_skipped'),
            self::optionalDate($row, 'remote_retry_after'),
            self::nullable($row, 'request_fingerprint'),
            ($group = self::nullable($row, 'split_group')) === null ? null : new DocumentId($group),
            is_numeric($row['split_part'] ?? null) ? (int) $row['split_part'] : null,
            // PostgreSQL answers a boolean, MySQL and MariaDB an integer (or its text); rows of 0.1 have no column.
            in_array($row['decided_automatically'] ?? false, [true, 1, '1', 't', 'true'], true),
            self::optionalDate($row, 'reopen_until'),
        );
    }

    /**
     * The payload of a row as stored: decrypted and decoded, card numbers NOT masked (the rewrite of rows written
     * before 0.2, `nowo:document-extract:mask-cards`, compares it with its masked form). Never returned to readers.
     *
     * @param array<string, mixed> $row with `id`, `tenant` and `payload`
     *
     * @throws UnreadablePayloadException
     *
     * @return array<array-key, mixed>
     */
    public function storedPayload(array $row): array
    {
        return $this->decode(new TenantId(self::str($row, 'tenant')), new DocumentId(self::str($row, 'id')), $row['payload'] ?? null);
    }

    /**
     * The payload column of a payload: card numbers masked, JSON, encrypted with a cipher (as {@see self::toRow()}
     * writes it).
     *
     * @param array<array-key, mixed> $payload
     */
    public function payloadColumn(TenantId $tenant, DocumentId $id, array $payload): string
    {
        $json = self::json(PanMasker::payload($payload));

        return $this->cipher instanceof PayloadCipherInterface ? $this->cipher->encrypt($tenant, $id, $json) : $json;
    }

    /**
     * UTC text of a date.
     */
    public static function date(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format(self::DATE);
    }

    /**
     * UTC text of an optional date.
     */
    private static function nullableDate(?DateTimeImmutable $date): ?string
    {
        return $date instanceof DateTimeImmutable ? self::date($date) : null;
    }

    /**
     * An optional date column.
     *
     * @param array<string, mixed> $row
     */
    private static function optionalDate(array $row, string $key): ?DateTimeImmutable
    {
        $text = self::nullable($row, $key);

        return $text === null ? null : self::toDate($text);
    }

    /**
     * A date of stored UTC text.
     */
    private static function toDate(string $text): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!' . self::DATE, substr($text, 0, 19), new DateTimeZone('UTC'));

        return $date !== false ? $date : throw new UnexpectedValueException('Corrupt extraction row.');
    }

    /**
     * Compact JSON.
     *
     * @param array<array-key, mixed> $data
     */
    private static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Decoded JSON object or list (empty when null), decrypted first with a cipher (bound to the tenant and the
     * extraction id). Fails closed: data that cannot be decrypted or decoded is never read as empty.
     *
     * @throws UnreadablePayloadException
     *
     * @return array<array-key, mixed>
     */
    private function decode(TenantId $tenant, DocumentId $id, mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }
        try {
            $plain = $this->cipher instanceof PayloadCipherInterface ? $this->cipher->decrypt($tenant, $id, $json) : $json;
            $data  = json_decode($plain, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException|RuntimeException $e) {
            // Never the content: the id and the exception class only.
            $this->logger->error('Document extract: the extracted data of a row cannot be read; the row is refused.', ['document_id' => $id->value, 'exception_class' => $e::class]);

            throw new UnreadablePayloadException('The extracted data of an extraction cannot be read.', $e->getCode(), $e);
        }
        if (!is_array($data)) {
            throw new UnreadablePayloadException('The extracted data of an extraction cannot be read.');
        }

        return $data;
    }

    /**
     * A required string column.
     *
     * @param array<string, mixed> $row
     */
    private static function str(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return is_string($value) ? $value : throw new UnexpectedValueException('Corrupt extraction row.');
    }

    /**
     * An optional string column.
     *
     * @param array<string, mixed> $row
     */
    private static function nullable(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * An integer column (drivers may return strings).
     *
     * @param array<string, mixed> $row
     */
    private static function int(array $row, string $key): int
    {
        $value = $row[$key] ?? null;

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : throw new UnexpectedValueException('Corrupt extraction row.'));
    }
}
