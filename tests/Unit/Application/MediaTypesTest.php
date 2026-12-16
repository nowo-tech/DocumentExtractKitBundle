<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use Nowo\DocumentExtractKitBundle\Application\MediaTypes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * Accepted sniffed types, canonical forms and the cheap page count.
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

    public function testCountsPdfPages(): void
    {
        $pdf = "%PDF-1.4\n1 0 obj << /Type /Pages /Count 3 >>\n2 0 obj << /Type /Page >>\n3 0 obj << /Type/Page >>\n4 0 obj <</Type /Page/Parent 1 0 R>>";

        self::assertSame(3, MediaTypes::pages('application/pdf', $pdf));
        self::assertSame(1, MediaTypes::pages('application/pdf', '%PDF-1.4 nothing'));
        self::assertSame(1, MediaTypes::pages('image/png', $pdf));
        self::assertTrue(MediaTypes::looksLikePdf($pdf));
        self::assertFalse(MediaTypes::looksLikePdf('PK zip'));
    }

    public function testCountsPagesOfAFile(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'docx-pages-');
        file_put_contents($path, "%PDF-1.4\n<< /Type /Page >> << /Type /Page >>");
        try {
            self::assertSame(2, MediaTypes::pagesOfFile('application/pdf', $path));
            self::assertSame(1, MediaTypes::pagesOfFile('image/png', $path));
            self::assertSame(1, MediaTypes::pagesOfFile('application/pdf', $path . '.missing'));
        } finally {
            unlink($path);
        }
    }
}
