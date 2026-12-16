<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Validation;

use Nowo\DocumentExtractKitBundle\Domain\Validation\IbanValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * IBAN mod-97 checksum and Spanish length check.
 */
#[CoversClass(IbanValidator::class)]
final class IbanValidatorTest extends TestCase
{
    public function testValidIbans(): void
    {
        self::assertTrue(IbanValidator::isValid('ES9121000418450200051332'));
        self::assertTrue(IbanValidator::isValid('GB82WEST12345698765432'));
        self::assertTrue(IbanValidator::isValid('DE89370400440532013000'));
    }

    public function testBadChecksum(): void
    {
        self::assertFalse(IbanValidator::isValid('ES9121000418450200051333'));
    }

    public function testBadShape(): void
    {
        self::assertFalse(IbanValidator::isValid(''));
        self::assertFalse(IbanValidator::isValid('es9121000418450200051332'));
        self::assertFalse(IbanValidator::isValid('ES91 2100 0418 4502 0005 1332'));
        self::assertFalse(IbanValidator::isValid('ES91'));
    }

    public function testSpanishLengthIsEnforced(): void
    {
        // Passes the generic shape, but a Spanish IBAN has exactly 24 characters.
        self::assertFalse(IbanValidator::isValid('ES911234567890123456789012'));
    }
}
