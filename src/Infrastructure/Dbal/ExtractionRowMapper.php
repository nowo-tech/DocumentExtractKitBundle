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
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use UnexpectedValueException;

use function array_map;
use function is_array;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Converts between an {@see Extraction} and a row of the extraction table. Dates are stored in UTC.
 */
final class ExtractionRowMapper
{
    /** Stored date format. */
    public const DATE = 'Y-m-d H:i:s';

    /**
     * The row of an extraction.
     *
     * @return array<string, int|string|null>
     */
    public static function toRow(Extraction $e): array
    {
        return [
            'id'               => $e->id->value,
            'tenant'           => $e->tenant->value,
            'document_type'    => $e->documentType,
            'status'           => $e->status->value,
            'version'          => $e->version,
            'source_ref'       => $e->source->reference,
            'media_type'       => $e->source->mediaType,
            'size_bytes'       => $e->source->size,
            'sha256'           => $e->source->sha256,
            'pages'            => $e->source->pages,
            'uploaded_by'      => $e->uploadedBy->value,
            'reviewed_by'      => $e->reviewedBy?->value,
            'subject_type'     => $e->subject?->type,
            'subject_id'       => $e->subject?->id,
            'engine'           => $e->engine,
            'model'            => $e->model,
            'confidence'       => $e->confidence === null ? null : (string) $e->confidence,
            'payload'          => $e->payload === [] ? null : self::json($e->payload),
            'issues'           => $e->issues === [] ? null : self::json(array_map(static fn (Issue $i): array => $i->toArray(), $e->issues)),
            'field_confidence' => $e->fieldConfidence === [] ? null : self::json($e->fieldConfidence),
            'party_matches'    => $e->partyMatches === [] ? null : self::json(array_map(static fn (PartyMatch $m): array => $m->toArray(), $e->partyMatches)),
            'failure'          => $e->failure,
            'attempts'         => $e->attempts,
            'created_at'       => self::date($e->createdAt),
            'updated_at'       => self::date($e->updatedAt),
            'reviewed_at'      => $e->reviewedAt === null ? null : self::date($e->reviewedAt),
            'source_purged_at' => $e->sourcePurgedAt === null ? null : self::date($e->sourcePurgedAt),
        ];
    }

    /**
     * The extraction of a row.
     *
     * @param array<string, mixed> $row
     *
     * @throws UnexpectedValueException on a corrupt row
     */
    public static function fromRow(array $row): Extraction
    {
        $status = ExtractionStatus::tryFrom(self::str($row, 'status')) ?? throw new UnexpectedValueException('Corrupt extraction row.');
        $issues = [];
        foreach (self::decode($row['issues'] ?? null) as $data) {
            $issue = is_array($data) ? Issue::fromArray($data) : null;
            if ($issue !== null) {
                $issues[] = $issue;
            }
        }
        $matches = [];
        foreach (self::decode($row['party_matches'] ?? null) as $role => $data) {
            $match = is_array($data) ? PartyMatch::fromArray($data) : null;
            if ($match !== null && is_string($role)) {
                $matches[$role] = $match;
            }
        }
        $confidence = [];
        foreach (self::decode($row['field_confidence'] ?? null) as $field => $value) {
            if (is_string($field) && (is_float($value) || is_int($value))) {
                $confidence[$field] = (float) $value;
            }
        }
        $payload = [];
        foreach (self::decode($row['payload'] ?? null) as $key => $value) {
            $payload[(string) $key] = $value;
        }

        return new Extraction(
            new DocumentId(self::str($row, 'id')),
            new TenantId(self::str($row, 'tenant')),
            self::str($row, 'document_type'),
            $status,
            new SourceFile(self::str($row, 'source_ref'), self::str($row, 'media_type'), self::int($row, 'size_bytes'), self::str($row, 'sha256'), self::int($row, 'pages')),
            new ActorId(self::str($row, 'uploaded_by')),
            self::toDate(self::str($row, 'created_at')),
            self::toDate(self::str($row, 'updated_at')),
            self::int($row, 'version'),
            SubjectRef::fromNullable(self::nullable($row, 'subject_type'), self::nullable($row, 'subject_id')),
            self::nullable($row, 'engine'),
            self::nullable($row, 'model'),
            is_numeric($row['confidence'] ?? null) ? (float) $row['confidence'] : null,
            $payload,
            $issues,
            $confidence,
            $matches,
            ($by = self::nullable($row, 'reviewed_by')) === null ? null : new ActorId($by),
            ($at = self::nullable($row, 'reviewed_at')) === null ? null : self::toDate($at),
            self::nullable($row, 'failure'),
            self::int($row, 'attempts'),
            ($purged = self::nullable($row, 'source_purged_at')) === null ? null : self::toDate($purged),
        );
    }

    /**
     * UTC text of a date.
     */
    public static function date(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format(self::DATE);
    }

    /**
     * A date of stored UTC text.
     */
    private static function toDate(string $text): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!' . self::DATE, \substr($text, 0, 19), new DateTimeZone('UTC'));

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
     * Decoded JSON object or list (empty when null or corrupt).
     *
     * @return array<array-key, mixed>
     */
    private static function decode(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($data) ? $data : [];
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
