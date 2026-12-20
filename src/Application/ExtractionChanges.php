<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;

use function array_key_exists;

/**
 * Builds the next version of an extraction: the given changes, the next version number and the current time.
 */
final class ExtractionChanges
{
    /**
     * The changed copy. Keys are constructor parameter names of {@see Extraction}.
     *
     * @param array{status?: ExtractionStatus, uploadedBy?: ActorId, subjects?: list<SubjectRef>, engine?: string|null, model?: string|null, confidence?: float|null, payload?: array<string, mixed>, issues?: list<Issue>, fieldConfidence?: array<string, float>, partyMatches?: array<string, list<PartyMatch>>, reviewedBy?: ActorId|null, reviewedAt?: DateTimeImmutable|null, failure?: string|null, attempts?: int, sourcePurgedAt?: DateTimeImmutable|null, duplicateOf?: DocumentId|null, idempotencyKey?: string|null, claimedAt?: DateTimeImmutable|null, retryAfter?: DateTimeImmutable|null, sourcePurgeAfter?: DateTimeImmutable|null, dataPurgeAfter?: DateTimeImmutable|null, dataPurgedAt?: DateTimeImmutable|null, region?: string|null, retention?: string|null, remoteSkipped?: string|null, remoteRetryAfter?: DateTimeImmutable|null, requestFingerprint?: string|null, splitGroup?: DocumentId|null, splitPart?: int|null, decidedAutomatically?: bool, reopenUntil?: DateTimeImmutable|null} $changes
     */
    public static function apply(Extraction $doc, array $changes, DateTimeImmutable $now): Extraction
    {
        return new Extraction(
            $doc->id,
            $doc->tenant,
            $doc->documentType,
            array_key_exists('status', $changes) ? $changes['status'] : $doc->status,
            $doc->source,
            array_key_exists('uploadedBy', $changes) ? $changes['uploadedBy'] : $doc->uploadedBy,
            $doc->createdAt,
            $now,
            $doc->version + 1,
            array_key_exists('subjects', $changes) ? $changes['subjects'] : $doc->subjects,
            array_key_exists('engine', $changes) ? $changes['engine'] : $doc->engine,
            array_key_exists('model', $changes) ? $changes['model'] : $doc->model,
            array_key_exists('confidence', $changes) ? $changes['confidence'] : $doc->confidence,
            array_key_exists('payload', $changes) ? $changes['payload'] : $doc->payload,
            array_key_exists('issues', $changes) ? $changes['issues'] : $doc->issues,
            array_key_exists('fieldConfidence', $changes) ? $changes['fieldConfidence'] : $doc->fieldConfidence,
            array_key_exists('partyMatches', $changes) ? $changes['partyMatches'] : $doc->partyMatches,
            array_key_exists('reviewedBy', $changes) ? $changes['reviewedBy'] : $doc->reviewedBy,
            array_key_exists('reviewedAt', $changes) ? $changes['reviewedAt'] : $doc->reviewedAt,
            array_key_exists('failure', $changes) ? $changes['failure'] : $doc->failure,
            array_key_exists('attempts', $changes) ? $changes['attempts'] : $doc->attempts,
            array_key_exists('sourcePurgedAt', $changes) ? $changes['sourcePurgedAt'] : $doc->sourcePurgedAt,
            array_key_exists('duplicateOf', $changes) ? $changes['duplicateOf'] : $doc->duplicateOf,
            array_key_exists('idempotencyKey', $changes) ? $changes['idempotencyKey'] : $doc->idempotencyKey,
            array_key_exists('claimedAt', $changes) ? $changes['claimedAt'] : $doc->claimedAt,
            array_key_exists('retryAfter', $changes) ? $changes['retryAfter'] : $doc->retryAfter,
            array_key_exists('sourcePurgeAfter', $changes) ? $changes['sourcePurgeAfter'] : $doc->sourcePurgeAfter,
            array_key_exists('dataPurgeAfter', $changes) ? $changes['dataPurgeAfter'] : $doc->dataPurgeAfter,
            array_key_exists('dataPurgedAt', $changes) ? $changes['dataPurgedAt'] : $doc->dataPurgedAt,
            array_key_exists('region', $changes) ? $changes['region'] : $doc->region,
            array_key_exists('retention', $changes) ? $changes['retention'] : $doc->retention,
            array_key_exists('remoteSkipped', $changes) ? $changes['remoteSkipped'] : $doc->remoteSkipped,
            array_key_exists('remoteRetryAfter', $changes) ? $changes['remoteRetryAfter'] : $doc->remoteRetryAfter,
            array_key_exists('requestFingerprint', $changes) ? $changes['requestFingerprint'] : $doc->requestFingerprint,
            array_key_exists('splitGroup', $changes) ? $changes['splitGroup'] : $doc->splitGroup,
            array_key_exists('splitPart', $changes) ? $changes['splitPart'] : $doc->splitPart,
            array_key_exists('decidedAutomatically', $changes) ? $changes['decidedAutomatically'] : $doc->decidedAutomatically,
            array_key_exists('reopenUntil', $changes) ? $changes['reopenUntil'] : $doc->reopenUntil,
        );
    }
}
