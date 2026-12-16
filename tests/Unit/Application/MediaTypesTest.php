<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use Nowo\DocumentExtractKitBundle\Application\MediaTypes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Accepted sniffed types, canonical forms and the lower bound of PDF page objects.
 */
#[CoversClass(MediaTypes::class)]
final class MediaTypesTest extends TestCase
{
    public function testAcceptsAndCanonicalises(): void
    {
        self::assertTrue(MediaTypes::accepts('application/pdf'));
        self::assertTrue(MediaTypes::accepts('application/csv'));
        self::assertFalse(MediaTypes::accepts('application/zip'));
        self::assertSame('text/csv', MediaTypes::canonical('application/csv'));
        self::assertSame('application/xml', MediaTypes::canonical('text/xml'));
        self::assertSame('image/png', MediaTypes::canonical('image/png'));
        self::assertTrue(MediaTypes::needsConversion('image/heic'));
        self::assertTrue(MediaTypes::needsConversion('image/heif'));
        self::assertFalse(MediaTypes::needsConversion('image/jpeg'));
    }

    public function testCountsVisiblePageObjectsOnly(): void
    {
        $pdf = "%PDF-1.4\n1 0 obj << /Type /Pages /Count 3 >>\n2 0 obj << /Type /Page >>\n3 0 obj << /Type/Page >>\n4 0 obj <</Type /Page/Parent 1 0 R>>";

        self::assertSame(3, MediaTypes::pageObjects($pdf));
        self::assertSame(0, MediaTypes::pageObjects('%PDF-1.5 pages in an object stream'));
        self::assertSame([1, 2, 0], [MediaTypes::pageTrees('/Type /Pages /Type /Page'), MediaTypes::pageTrees('/Type/Pages /Type /Pages'), MediaTypes::pageTrees('/Type /Page /Type /PagesX')]);
        self::assertTrue(MediaTypes::looksLikePdf($pdf));
        self::assertFalse(MediaTypes::looksLikePdf('PK zip'));
    }
}
