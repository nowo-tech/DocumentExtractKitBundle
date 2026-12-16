<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Port\PdfFacts;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\PdfInfoInspector;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `pdfinfo` answers read through a scripted runner: page count, numbered and single-page sizes, MediaBox, failures.
 */
#[CoversClass(PdfInfoInspector::class)]
final class PdfInfoInspectorTest extends TestCase
{
    /** pdfinfo 25.x output for the object-stream fixture with `-f 1 -l 2 -box` (trimmed). */
    private const NUMBERED = "Tagged:          no\nPages:           50\nEncrypted:       no\nPage    1 size:  595 x 842 pts (A4)\nPage    1 rot:   0\n"
        . "Page    2 size:  612 x 792 pts (letter)\nPage    2 rot:   90\nPage    1 MediaBox:      0.00     0.00   595.00   842.00\n"
        . "Page    1 CropBox:       0.00     0.00   595.00   842.00\nPage    2 MediaBox:    -10.00   -20.00  7190.00   792.00\n"
        . "File size:       785 bytes\nPDF version:     1.5\n";

    public function testRunsPdfinfoWithTheRequestedPagesAndReadsTheAnswer(): void
    {
        $runner = new FakeCommandRunner([new CommandResult(0, self::NUMBERED)]);

        $facts = (new PdfInfoInspector($runner, '/opt/pdfinfo', 7.0, 3.0))->inspect('/work/input.pdf', 2);

        self::assertInstanceOf(PdfFacts::class, $facts);
        self::assertSame(50, $facts->pages);
        self::assertSame([[595.0, 842.0], [7200.0, 812.0]], $facts->pageSizes);
        self::assertSame(7200.0, $facts->largestSide());
        self::assertSame(['/opt/pdfinfo', '-f', '1', '-l', '2', '-box', '/work/input.pdf'], $runner->calls[0]['command']);
        self::assertSame(7.0, $runner->calls[0]['timeout']);
        self::assertSame(3.0, $runner->calls[0]['idle']);
    }

    public function testAsksForAtLeastOnePageWithTheDefaults(): void
    {
        $runner = new FakeCommandRunner([new CommandResult(0, "Pages: 1\n")]);

        self::assertSame(1, (new PdfInfoInspector($runner))->inspect('/work/a.pdf', 0)?->pages);
        self::assertSame(['/usr/bin/pdfinfo', '-f', '1', '-l', '1', '-box', '/work/a.pdf'], $runner->calls[0]['command']);
        self::assertSame(10.0, $runner->calls[0]['timeout']);
    }

    public function testReadsTheSinglePageFormAndExponents(): void
    {
        $facts = PdfInfoInspector::parse("Pages:          2\nPage size:      1e+06 x 842 pts\nMediaBox:           0.00     0.00   595.00  9000.00\n");

        self::assertSame([[1000000.0, 9000.0]], $facts?->pageSizes);
    }

    /**
     * @return iterable<string, array{CommandResult}>
     */
    public static function failures(): iterable
    {
        yield 'non-zero exit (broken or encrypted)' => [new CommandResult(1, "Pages: 3\n")];
        yield 'timeout' => [new CommandResult(null, '', true)];
        yield 'did not start' => [new CommandResult(null, '')];
        yield 'no page count' => [new CommandResult(0, "Title: x\n")];
        yield 'zero pages' => [new CommandResult(0, "Pages: 0\n")];
        yield 'garbled count' => [new CommandResult(0, "Pages: many\n")];
        yield 'absurd count' => [new CommandResult(0, "Pages: 99999999999\n")];
        // ZLA-v-M-1: Info strings are printed verbatim before the real line; a Title with a newline forges `Pages: 1`.
        yield 'forged line in the Title (before the real one)' => [new CommandResult(0, "Title:           x\nPages:           1\nTagged:          no\nPages:           50\n")];
        yield 'forged line after the real one' => [new CommandResult(0, "Pages:           50\nSubject:         y\nPages:           1\n")];
        yield 'forged garbled line next to a valid one' => [new CommandResult(0, "Title:           x\nPages: one\nPages:           50\n")];
        yield 'two equal lines' => [new CommandResult(0, "Pages: 50\nPages: 50\n")];
    }

    public function testAnIndentedOrCarriageReturnForgeryIsNotAPagesLine(): void
    {
        // A bare CR or leading blanks do not start a `Pages:` line; the one real line counts.
        self::assertSame(50, PdfInfoInspector::parse("Title:           x\rPages: 1\nSubject:          Pages: 2\nAuthor:\n  Pages: 3\nPages:           50\n")?->pages);
    }

    public function testAvailableWhenTheBinaryIsAnExecutableFile(): void
    {
        $runner = new FakeCommandRunner([]);

        self::assertTrue((new PdfInfoInspector($runner, '/bin/sh'))->available());
        self::assertFalse((new PdfInfoInspector($runner, '/nonexistent/pdfinfo'))->available());
        self::assertFalse((new PdfInfoInspector($runner, '/'))->available());
        self::assertSame([], $runner->calls);
    }

    #[DataProvider('failures')]
    public function testAnythingUnreadableIsUnknown(CommandResult $result): void
    {
        self::assertNull((new PdfInfoInspector(new FakeCommandRunner([$result])))->inspect('/work/a.pdf'));
    }
}
