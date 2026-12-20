<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Validation;

use Nowo\DocumentExtractKitBundle\Domain\Validation\BicValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * BIC shape (ISO 9362) and country code check.
 */
#[CoversClass(BicValidator::class)]
final class BicValidatorTest extends TestCase
{
    public function testValidBics(): void
    {
        self::assertTrue(BicValidator::isValid('DEMODEFF'));
        self::assertTrue(BicValidator::isValid('DEMODEFFXXX'));
        self::assertTrue(BicValidator::isValid('EJEMESM1A2B'));
        self::assertTrue(BicValidator::isValid('BANKXK22'));
    }

    public function testBadShape(): void
    {
        self::assertFalse(BicValidator::isValid(''));
        self::assertFalse(BicValidator::isValid('DEMODEF'));
        self::assertFalse(BicValidator::isValid('DEMODEFFXX'));
        self::assertFalse(BicValidator::isValid('DEMODEFFXXXX'));
        self::assertFalse(BicValidator::isValid('demodeff'));
        self::assertFalse(BicValidator::isValid('D3MODEFF'));
        self::assertFalse(BicValidator::isValid('DEMO DEFF'));
    }

    public function testUnknownCountry(): void
    {
        self::assertFalse(BicValidator::isValid('DEMOZZFF'));
        self::assertFalse(BicValidator::isValid('DEMOEUFFXXX'));
    }
}
