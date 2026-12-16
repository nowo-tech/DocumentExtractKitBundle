<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Exception;

use DateTimeImmutable;
use Exception;
use Nowo\DocumentExtractKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\DocumentExtractKitException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineBudgetExceededException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExportRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExtractionNotFoundException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\IntakeRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\InvalidReviewDataException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\StaleExtractionException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Domain exceptions: stable error codes, message keys and carried data.
 */
#[CoversClass(DocumentExtractKitException::class)]
#[CoversClass(AccessDeniedException::class)]
#[CoversClass(EngineBudgetExceededException::class)]
#[CoversClass(EngineDeclinedException::class)]
#[CoversClass(EngineFailedException::class)]
#[CoversClass(ExportRefusedException::class)]
#[CoversClass(ExtractionNotFoundException::class)]
#[CoversClass(IntakeRefusedException::class)]
#[CoversClass(InvalidReviewDataException::class)]
#[CoversClass(StaleExtractionException::class)]
final class ExceptionsTest extends TestCase
{
    public function testSimpleExceptionsHaveStableCodesAndKeys(): void
    {
        $expected = [
            [new ExtractionNotFoundException(), 'DOCX_002', 'No such extraction.'],
            [new StaleExtractionException(), 'DOCX_003', 'The extraction changed since it was loaded.'],
            [new InvalidReviewDataException(), 'DOCX_004', 'The corrected fields do not fit the document type.'],
            [new EngineDeclinedException(), 'DOCX_006', 'The engine declined the document.'],
            [new ExportRefusedException(), 'DOCX_007', 'The export cannot be produced.'],
            [new AccessDeniedException(), 'DOCX_008', 'Access denied.'],
        ];
        foreach ($expected as [$e, $code, $message]) {
            self::assertSame($code, $e->errorCode());
            self::assertSame('document_extract.error.' . $code, $e->messageKey());
            self::assertSame($message, $e->getMessage());
        }
    }

    public function testInvalidReviewDataCarriesFields(): void
    {
        self::assertSame([], (new InvalidReviewDataException())->fields);
        self::assertSame(['total'], (new InvalidReviewDataException(['total']))->fields);
    }

    public function testBudgetExceeded(): void
    {
        $at = new DateTimeImmutable('2026-05-05');
        $e  = new EngineBudgetExceededException('daily_cap', $at);
        self::assertSame('DOCX_009', $e->errorCode());
        self::assertSame('daily_cap', $e->reason);
        self::assertSame($at, $e->retryAfter);
        self::assertNull((new EngineBudgetExceededException('x'))->retryAfter);
        self::assertSame('A budget cap refused the engine call.', $e->getMessage());
    }

    public function testEngineFailedDefaultsAndExtras(): void
    {
        $e = new EngineFailedException('timeout');
        self::assertSame('DOCX_005', $e->errorCode());
        self::assertSame('The extraction engine failed (timeout).', $e->getMessage());
        self::assertFalse($e->transient);
        self::assertTrue($e->reachedProvider);
        self::assertNull($e->usage);
        self::assertNull($e->getPrevious());

        $previous = new Exception('boom');
        $usage    = new EngineUsage(2);
        $full     = new EngineFailedException('rate_limited', true, $previous, false, $usage);
        self::assertTrue($full->transient);
        self::assertFalse($full->reachedProvider);
        self::assertSame($usage, $full->usage);
        self::assertSame($previous, $full->getPrevious());
    }

    public function testIntakeRefused(): void
    {
        $e = new IntakeRefusedException(IntakeRefusedException::INFECTED);
        self::assertSame('DOCX_001', $e->errorCode());
        self::assertSame('infected', $e->reason);
        self::assertSame('document_extract.error.intake.infected', $e->messageKey());
        self::assertSame('The document was refused at intake (infected).', $e->getMessage());
        foreach ([IntakeRefusedException::TYPE, IntakeRefusedException::SIZE, IntakeRefusedException::PAGES, IntakeRefusedException::EMPTY, IntakeRefusedException::INFECTED, IntakeRefusedException::SCAN_FAILED, IntakeRefusedException::DOCUMENT_TYPE, IntakeRefusedException::STORAGE, IntakeRefusedException::CONVERTER, IntakeRefusedException::SUBJECT, IntakeRefusedException::IDEMPOTENCY_KEY] as $reason) {
            self::assertSame('document_extract.error.intake.' . $reason, (new IntakeRefusedException($reason))->messageKey());
        }
    }
}
