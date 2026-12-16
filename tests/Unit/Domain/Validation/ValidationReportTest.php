<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Validation;

use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Domain\Validation\ValidationReport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Report aggregation: clamping, error caps and overall confidence.
 */
#[CoversClass(ValidationReport::class)]
final class ValidationReportTest extends TestCase
{
    public function testClampsAndRoundsConfidences(): void
    {
        $report = new ValidationReport([], ['a' => 1.5, 'b' => -0.2, 'c' => 0.12345]);
        self::assertSame(['a' => 1.0, 'b' => 0.0, 'c' => 0.123], $report->fieldConfidence);
    }

    public function testErrorsCapTheirFieldAndChildren(): void
    {
        $report = new ValidationReport(
            [Issue::error('LINE_AMOUNT_MISMATCH', 'lines.0'), Issue::warning('X_WARN', 'other'), Issue::error('GLOBAL_ERR', '')],
            ['lines.0.amount' => 0.95, 'lines.0' => 0.9, 'lines.01.amount' => 0.9, 'other' => 0.9, 'lines.0.low' => 0.1],
        );
        self::assertSame(0.3, $report->fieldConfidence['lines.0.amount']);
        self::assertSame(0.3, $report->fieldConfidence['lines.0']);
        self::assertSame(0.9, $report->fieldConfidence['lines.01.amount']);
        self::assertSame(0.9, $report->fieldConfidence['other']);
        self::assertSame(0.1, $report->fieldConfidence['lines.0.low']);
    }

    public function testConfidenceIsMeanMinusErrorPenalty(): void
    {
        self::assertSame(0.0, (new ValidationReport([], []))->confidence());
        self::assertSame(0.8, (new ValidationReport([], ['a' => 0.9, 'b' => 0.7]))->confidence());
        self::assertSame(0.6, (new ValidationReport([Issue::error('BAD_THING', 'zzz')], ['a' => 0.9, 'b' => 0.7]))->confidence());
        self::assertSame(0.8, (new ValidationReport([Issue::warning('JUST_WARN', 'a')], ['a' => 0.9, 'b' => 0.7]))->confidence());
        self::assertSame(0.0, (new ValidationReport([Issue::error('E_ONE'), Issue::error('E_TWO'), Issue::error('E_THREE')], ['a' => 0.5]))->confidence());
    }

    public function testCountsAndCodes(): void
    {
        $issues = [Issue::error('E_ONE'), Issue::error('E_SKIPPED'), Issue::warning('W_ONE')];
        // Callers may hand over a filtered (non-list) array; the report re-indexes it.
        unset($issues[1]);
        /** @phpstan-ignore argument.type */
        $report = new ValidationReport($issues, []);
        self::assertSame(1, $report->errorCount());
        self::assertSame(['E_ONE', 'W_ONE'], $report->codes());
        self::assertSame([0, 1], array_keys($report->issues));
    }
}
