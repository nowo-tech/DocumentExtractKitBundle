<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Validation;

use Nowo\DocumentExtractKitBundle\Domain\Validation\CupsValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Spanish supply point code (CUPS) shape and control letters.
 */
#[CoversClass(CupsValidator::class)]
final class CupsValidatorTest extends TestCase
{
    public function testValidCodes(): void
    {
        // 0021000000000001 mod 529 = 44 → 44 div 23 = 1 (R), 44 mod 23 = 21 (K).
        self::assertTrue(CupsValidator::isValid('ES0021000000000001RK'));
        self::assertTrue(CupsValidator::isValid('ES0021000000000001RK0F'));
        // 0031405912345678 mod 529 = 347 → 15 (S), 2 (W).
        self::assertTrue(CupsValidator::isValid('ES0031405912345678SW1P'));
    }

    public function testWrongControlLetters(): void
    {
        self::assertFalse(CupsValidator::isValid('ES0021000000000001KR'));
        self::assertFalse(CupsValidator::isValid('ES0031405912345678SX'));
    }

    public function testBadShape(): void
    {
        self::assertFalse(CupsValidator::isValid(''));
        self::assertFalse(CupsValidator::isValid('FR0021000000000001RK'));
        self::assertFalse(CupsValidator::isValid('ES002100000000001RK'));
        self::assertFalse(CupsValidator::isValid('ES0021000000000001RKAB'));
    }

    public function testLooksLike(): void
    {
        self::assertTrue(CupsValidator::looksLike('ES0021000000000001RK'));
        self::assertTrue(CupsValidator::looksLike('ES0021000000000001KRAB'));
        self::assertFalse(CupsValidator::looksLike('METER12345'));
        self::assertFalse(CupsValidator::looksLike('ES00210000000000010'));
    }
}
