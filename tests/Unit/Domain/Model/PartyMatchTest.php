<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Model;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Party match candidate: confidence bounds, reason format and array round trip.
 */
#[CoversClass(PartyMatch::class)]
final class PartyMatchTest extends TestCase
{
    public function testConfidenceIsRoundedToThreeDecimals(): void
    {
        $m = new PartyMatch(new SubjectRef('company', '1'), 0.123456, PartyMatch::TAX_ID_EXACT);
        self::assertSame(0.123, $m->confidence);
    }

    public function testBoundsAreInclusive(): void
    {
        self::assertSame(0.0, (new PartyMatch(new SubjectRef('c', '1'), 0.0, PartyMatch::NAME_SIMILAR))->confidence);
        self::assertSame(1.0, (new PartyMatch(new SubjectRef('c', '1'), 1.0, PartyMatch::IBAN_EXACT))->confidence);
    }

    public function testConfidenceOutOfRange(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PartyMatch(new SubjectRef('c', '1'), 1.01, PartyMatch::EMAIL_EXACT);
    }

    public function testNegativeConfidence(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PartyMatch(new SubjectRef('c', '1'), -0.01, PartyMatch::EMAIL_EXACT);
    }

    public function testReasonFormat(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid match reason.');
        new PartyMatch(new SubjectRef('c', '1'), 0.5, 'Bad Reason');
    }

    public function testReasonTooLong(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PartyMatch(new SubjectRef('c', '1'), 0.5, 'a' . str_repeat('b', 32));
    }

    public function testArrayRoundTrip(): void
    {
        $m    = new PartyMatch(new SubjectRef('company', 'x-1'), 0.9, PartyMatch::NAME_SIMILAR);
        $data = $m->toArray();
        self::assertSame(['subject_type' => 'company', 'subject_id' => 'x-1', 'confidence' => 0.9, 'reason' => 'name_similar'], $data);
        self::assertEquals($m, PartyMatch::fromArray($data));
    }

    public function testFromArrayAcceptsIntConfidence(): void
    {
        $m = PartyMatch::fromArray(['subject_type' => 'c', 'subject_id' => '1', 'confidence' => 1, 'reason' => 'tax_id_exact']);
        self::assertSame(1.0, $m?->confidence);
    }

    public function testFromArrayRejectsMalformed(): void
    {
        $ok = ['subject_type' => 'c', 'subject_id' => '1', 'confidence' => 0.5, 'reason' => 'r'];
        self::assertNotNull(PartyMatch::fromArray($ok));
        self::assertNull(PartyMatch::fromArray([]));
        self::assertNull(PartyMatch::fromArray(['subject_type' => 1] + $ok));
        self::assertNull(PartyMatch::fromArray(['subject_id' => 1] + $ok));
        self::assertNull(PartyMatch::fromArray(['confidence' => '0.5'] + $ok));
        self::assertNull(PartyMatch::fromArray(['reason' => null] + $ok));
        self::assertNull(PartyMatch::fromArray(['confidence' => 2.0] + $ok));
        self::assertNull(PartyMatch::fromArray(['subject_type' => 'BAD'] + $ok));
    }
}
