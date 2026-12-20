<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\SourceFile;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;

use function hash;
use function is_int;

/**
 * Builds {@see Extraction} rows for tests with sensible defaults (tenant `acme`, type `fake`, uploader `alice`,
 * created 2026-01-01 10:00 UTC, a PDF source `acme/<id>`).
 */
final class Extractions
{
    public const NOW = '2026-01-01 10:00:00';

    /**
     * @param list<SubjectRef> $subjects
     * @param array<string, mixed> $payload
     * @param list<Issue> $issues
     * @param array<string, float> $fieldConfidence
     * @param array<string, list<PartyMatch>> $partyMatches
     */
    public static function make(
        DocumentId|int $id = 1,
        ExtractionStatus $status = ExtractionStatus::Queued,
        string $tenant = 'acme',
        string $documentType = 'fake',
        string $uploadedBy = 'alice',
        string $createdAt = self::NOW,
        ?string $updatedAt = null,
        int $version = 1,
        array $subjects = [],
        array $payload = [],
        array $issues = [],
        array $fieldConfidence = [],
        array $partyMatches = [],
        ?string $engine = null,
        ?float $confidence = null,
        ?string $reviewedBy = null,
        ?DateTimeImmutable $reviewedAt = null,
        ?string $failure = null,
        int $attempts = 0,
        ?DateTimeImmutable $sourcePurgedAt = null,
        ?string $idempotencyKey = null,
        ?DateTimeImmutable $claimedAt = null,
        ?DateTimeImmutable $retryAfter = null,
        ?DateTimeImmutable $sourcePurgeAfter = null,
        ?DateTimeImmutable $dataPurgeAfter = null,
        ?DateTimeImmutable $dataPurgedAt = null,
        string $mediaType = 'application/pdf',
        int $pages = 1,
        string $content = 'file',
        ?string $reference = null,
        DocumentId|int|null $duplicateOf = null,
        DocumentId|int|null $splitGroup = null,
        ?int $splitPart = null,
        bool $decidedAutomatically = false,
        ?DateTimeImmutable $reopenUntil = null,
    ): Extraction {
        $id          = is_int($id) ? SequentialIdGenerator::id($id) : $id;
        $duplicateOf = is_int($duplicateOf) ? SequentialIdGenerator::id($duplicateOf) : $duplicateOf;
        $splitGroup  = is_int($splitGroup) ? SequentialIdGenerator::id($splitGroup) : $splitGroup;

        return new Extraction(
            $id,
            new TenantId($tenant),
            $documentType,
            $status,
            new SourceFile($reference ?? $tenant . '/' . $id->value, $mediaType, 4, hash('sha256', $content), $pages),
            new ActorId($uploadedBy),
            new DateTimeImmutable($createdAt),
            new DateTimeImmutable($updatedAt ?? $createdAt),
            $version,
            $subjects,
            $engine,
            null,
            $confidence,
            $payload,
            $issues,
            $fieldConfidence,
            $partyMatches,
            $reviewedBy !== null ? new ActorId($reviewedBy) : null,
            $reviewedAt,
            $failure,
            $attempts,
            $sourcePurgedAt,
            $duplicateOf,
            $idempotencyKey,
            $claimedAt,
            $retryAfter,
            $sourcePurgeAfter,
            $dataPurgeAfter,
            $dataPurgedAt,
            splitGroup: $splitGroup,
            splitPart: $splitPart,
            decidedAutomatically: $decidedAutomatically,
            reopenUntil: $reopenUntil,
        );
    }
}
