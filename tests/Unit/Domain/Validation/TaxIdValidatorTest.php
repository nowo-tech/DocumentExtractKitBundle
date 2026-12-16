<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Validation;

use Nowo\DocumentExtractKitBundle\Domain\Validation\TaxIdValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Spanish NIF/NIE/CIF check digits and foreign VAT fallback.
 */
#[CoversClass(TaxIdValidator::class)]
final class TaxIdValidatorTest extends TestCase
{
    #[DataProvider('cases')]
    public function testCheck(string $id, string $expected): void
    {
        self::assertSame($expected, TaxIdValidator::check($id));
    }

    /** @return iterable<string, array{string, string}> */
    public static function cases(): iterable
    {
        yield 'nif' => ['12345678Z', TaxIdValidator::VALID];
        yield 'nif with ES prefix' => ['ES12345678Z', TaxIdValidator::VALID];
        yield 'nif wrong letter' => ['12345678A', TaxIdValidator::INVALID];
        yield 'nie X' => ['X1234567L', TaxIdValidator::VALID];
        yield 'nie wrong letter' => ['X1234567A', TaxIdValidator::INVALID];
        yield 'special K' => ['K1234567L', TaxIdValidator::VALID];
        yield 'cif digit control' => ['A58818501', TaxIdValidator::VALID];
        yield 'cif digit control wrong' => ['A58818502', TaxIdValidator::INVALID];
        yield 'cif digit control but letter given for A' => ['A5881850A', TaxIdValidator::INVALID];
        yield 'cif letter control' => ['P5881850A', TaxIdValidator::VALID];
        yield 'cif letter control with digit' => ['P58818501', TaxIdValidator::INVALID];
        yield 'cif either control digit' => ['C58818501', TaxIdValidator::VALID];
        yield 'cif either control letter' => ['C5881850A', TaxIdValidator::VALID];
        yield 'cif either control wrong' => ['C5881850B', TaxIdValidator::INVALID];
        yield 'cif letter control H' => ['Q2826000H', TaxIdValidator::VALID];
        yield 'foreign vat' => ['FR12345678901', TaxIdValidator::UNVERIFIED];
        yield 'ES prefixed garbage' => ['ES123', TaxIdValidator::INVALID];
        yield 'garbage' => ['!!', TaxIdValidator::INVALID];
        yield 'too short foreign' => ['A', TaxIdValidator::INVALID];
    }
}
