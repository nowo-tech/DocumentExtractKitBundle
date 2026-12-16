<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Export;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SourceFile;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * Builds approved bank-statement extractions for the export tests.
 */
final class ExtractionFactory
{
    /**
     * @param array<string, mixed> $payload
     * @param list<SubjectRef> $subjects
     */
    public static function approved(array $payload, array $subjects = [], ?float $confidence = 0.98765, string $id = '0190a1b2-c3d4-7e5f-8a6b-0123456789ab'): Extraction
    {
        $at = new DateTimeImmutable('2026-02-01T10:00:00+00:00');

        return new Extraction(
            new DocumentId($id),
            new TenantId('acme'),
            'bank_statement',
            ExtractionStatus::Approved,
            new SourceFile('aa/bb/cc', 'text/plain', 10, str_repeat('a', 64), 1),
            new ActorId('user-1'),
            $at,
            $at,
            subjects: $subjects,
            engine: 'norma43',
            confidence: $confidence,
            payload: $payload,
            reviewedBy: new ActorId('user-2'),
            reviewedAt: $at,
        );
    }
}
