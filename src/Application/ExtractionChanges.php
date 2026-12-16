<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;

use function array_key_exists;

/**
 * Builds the next version of an extraction: the given fields replaced, `version` + 1, `updatedAt` = now.
 */
final class ExtractionChanges
{
    /**
     * The changed copy. Keys are constructor parameter names of {@see Extraction}.
     *
     * @param array<string, mixed> $changes
     */
    public static function apply(Extraction $doc, array $changes, DateTimeImmutable $now): Extraction
    {
        $pick = static fn (string $key, mixed $current): mixed => array_key_exists($key, $changes) ? $changes[$key] : $current;

        // @phpstan-ignore argument.type (values come from the bundle's own callers, typed at each call site)
        return new Extraction(
            $doc->id,
            $doc->tenant,
            $doc->documentType,
            $pick('status', $doc->status),
            $doc->source,
            $pick('uploadedBy', $doc->uploadedBy),
            $doc->createdAt,
            $now,
            $doc->version + 1,
            $pick('subject', $doc->subject),
            $pick('engine', $doc->engine),
            $pick('model', $doc->model),
            $pick('confidence', $doc->confidence),
            $pick('payload', $doc->payload),
            $pick('issues', $doc->issues),
            $pick('fieldConfidence', $doc->fieldConfidence),
            $pick('partyMatches', $doc->partyMatches),
            $pick('reviewedBy', $doc->reviewedBy),
            $pick('reviewedAt', $doc->reviewedAt),
            $pick('failure', $doc->failure),
            $pick('attempts', $doc->attempts),
            $pick('sourcePurgedAt', $doc->sourcePurgedAt),
        );
    }
}
