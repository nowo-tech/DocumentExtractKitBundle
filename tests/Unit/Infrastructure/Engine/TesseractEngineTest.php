<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfFacts;
use Nowo\DocumentExtractKitBundle\Domain\Type\ReceiptType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\TesseractEngine;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandResult;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakePdfInspector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_slice;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function implode;
use function pack;
use function preg_replace;
use function preg_split;
use function trim;

/**
 * Local OCR over scripted `tesseract` (TSV output) and `pdftoppm`, with the pixel limits.
 */
#[CoversClass(TesseractEngine::class)]
final class TesseractEngineTest extends TestCase
{
    private string $work;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/dx-ocr-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        @rmdir($this->work);
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    private function engine(FakeCommandRunner $runner, string $tesseract = '/bin/sh', string $pdftoppm = '/bin/sh', ?FakePdfInspector $pdfs = null): TesseractEngine
    {
        return new TesseractEngine($runner, new TempFiles($this->work), $pdfs ?? new FakePdfInspector(), $tesseract, $pdftoppm, 'spa+eng', 20.0, 10.0, 3);
    }

    /**
     * Tesseract's TSV for a text: one line per text line (block 1, paragraph 1), every word at `$confidence`.
     */
    private static function tsv(string $text, float|string $confidence = 90): string
    {
        $rows = ["level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext", "1\t1\t0\t0\t0\t0\t0\t0\t800\t600\t-1\t", "2\t1\t1\t0\t0\t0\t0\t0\t800\t600\t-1\t"];
        foreach (explode("\n", trim($text)) as $l => $line) {
            $rows[] = "4\t1\t1\t1\t" . ($l + 1) . "\t0\t0\t0\t800\t20\t-1\t";
            foreach (preg_split('/\s+/', trim($line)) ?: [] as $w => $word) {
                $rows[] = "5\t1\t1\t1\t" . ($l + 1) . "\t" . ($w + 1) . "\t0\t0\t10\t10\t{$confidence}\t{$word}";
            }
        }

        return implode("\n", $rows) . "\n";
    }

    /**
     * The text as the TSV rebuild gives it back: single spaces, no empty lines.
     */
    private static function normalised(string $text): string
    {
        return (string) preg_replace(['/[ \t]+/', '/\n+/'], [' ', "\n"], trim($text));
    }

    /**
     * An input reading a PNG made of a signature and an IHDR header only (enough for the size check).
     */
    private function png(int $width, int $height): ExtractionInput
    {
        $path          = sys_get_temp_dir() . '/dx-png-' . bin2hex(random_bytes(6)) . '.png';
        $this->files[] = $path;
        file_put_contents($path, "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NNCCCCC', $width, $height, 8, 0, 0, 0, 0) . pack('N', 0));

        return new ExtractionInput(new DocumentId('0190a1b2-c3d4-7e5f-8a6b-0123456789ab'), new TenantId('acme'), new ActorId('user-1'), 'image/png', $path, 1);
    }

    private function receipt(): string
    {
        return (string) file_get_contents(Fixture::path('receipt.txt'));
    }

    private function assertFails(string $reason, TesseractEngine $engine, ExtractionInput $input): void
    {
        try {
            $engine->extract($input, new ReceiptType());
            self::fail('expected failure');
        } catch (EngineFailedException $e) {
            self::assertSame($reason, $e->reason);
            self::assertFalse($e->transient);
        }
    }

    public function testDescribesItself(): void
    {
        $engine = $this->engine(new FakeCommandRunner());
        $tenant = new TenantId('acme');

        self::assertSame('tesseract', $engine->name());
        self::assertSame(EngineKind::Local, $engine->kind());
        self::assertTrue($engine->isAvailable($tenant));
        self::assertFalse($this->engine(new FakeCommandRunner(), '/nonexistent/tesseract')->isAvailable($tenant));
        self::assertNull($engine->region($tenant));
        self::assertNull($engine->retention($tenant));
        self::assertFalse($engine->meteredByHost());
        self::assertNull($engine->model($tenant));
        self::assertSame(0, $engine->estimate(Fixture::input('receipt.txt', 'image/png'), new ReceiptType())->pages);
    }

    public function testSupportsImagesAndPdfsOnlyWhenPdftoppmExists(): void
    {
        $type = new ReceiptType();

        foreach (['image/jpeg', 'image/png', 'image/tiff', 'image/gif', 'image/webp'] as $mediaType) {
            self::assertTrue($this->engine(new FakeCommandRunner())->supports(Fixture::input('receipt.txt', $mediaType), $type), $mediaType);
        }
        self::assertTrue($this->engine(new FakeCommandRunner())->supports(Fixture::input('receipt.txt', 'application/pdf'), $type));
        self::assertFalse($this->engine(new FakeCommandRunner(), '/bin/sh', '/nonexistent/pdftoppm')->supports(Fixture::input('receipt.txt', 'application/pdf'), $type));
        self::assertFalse($this->engine(new FakeCommandRunner())->supports(Fixture::input('receipt.txt', 'image/bmp'), $type));
        self::assertFalse($this->engine(new FakeCommandRunner())->supports(Fixture::input('receipt.txt', 'text/plain'), $type));
    }

    public function testOcrOfAnImageRebuildsTheTextAndItsConfidence(): void
    {
        $runner = new FakeCommandRunner([new CommandResult(0, self::tsv($this->receipt(), '91.4'))]);

        $candidate = $this->engine($runner)->extract($this->png(1240, 1754), new ReceiptType());

        self::assertSame(self::normalised($this->receipt()), $candidate->text);
        self::assertSame(0.914, $candidate->textConfidence);
        self::assertSame(0.5, $candidate->defaultConfidence);
        self::assertSame(1, $candidate->usage->pages);
        self::assertSame('2.15', $candidate->fields['total']);
        self::assertCount(1, $runner->calls);
        $command = $runner->calls[0]['command'];
        self::assertSame('/bin/sh', $command[0]);
        self::assertStringEndsWith('/input.png', $command[1]);
        self::assertSame(['stdout', '-l', 'spa+eng', '--psm', '6', 'tsv'], array_slice($command, 2));
        self::assertSame(20.0, $runner->calls[0]['timeout']);
        self::assertSame(10.0, $runner->calls[0]['idle']);
        self::assertSame([], glob($this->work . '/nowo-dx-*') ?: []);
    }

    public function testAnImageOverThePixelLimitIsRefusedBeforeOcr(): void
    {
        $runner = new FakeCommandRunner();

        // A tiny file claiming 30 000 × 30 000 pixels (900 MP) — a decompression bomb for Leptonica.
        $this->assertFails('too_large', $this->engine($runner), $this->png(30000, 30000));
        self::assertSame([], $runner->calls);
    }

    public function testAnImageWithoutReadableDimensionsIsRefused(): void
    {
        $runner = new FakeCommandRunner();

        $this->assertFails('unreadable', $this->engine($runner), Fixture::input('receipt.txt', 'image/png'));
        self::assertSame([], $runner->calls);
    }

    public function testPdfPagesAreRenderedWithinThePixelLimitThenReadInOrder(): void
    {
        $render = static function (array $command): CommandResult {
            $prefix = end($command);
            self::assertIsString($prefix);
            file_put_contents($prefix . '-2.png', 'p2');
            file_put_contents($prefix . '-1.png', 'p1');

            return new CommandResult(0, '');
        };
        $runner = new FakeCommandRunner([
            $render,
            new CommandResult(0, self::tsv('First page text 12345', 80)),
            new CommandResult(0, self::tsv("Second page\ntext 67890", 90)),
        ]);
        $pdfs = new FakePdfInspector(new PdfFacts(2, [[595.0, 842.0], [612.0, 792.0]]));

        $candidate = $this->engine($runner, pdfs: $pdfs)->extract(Fixture::input('receipt.txt', 'application/pdf', 2), new ReceiptType());

        self::assertSame("First page text 12345\n\f\nSecond page\ntext 67890", $candidate->text);
        self::assertSame(0.85, $candidate->textConfidence);
        self::assertSame(2, $candidate->usage->pages);
        self::assertCount(3, $runner->calls);
        self::assertSame(['-r', '300', '-gray', '-png', '-f', '1', '-l', '3', '-W', '3509', '-H', '3509'], array_slice($runner->calls[0]['command'], 1, 12));
        self::assertStringEndsWith('/input.pdf', $runner->calls[0]['command'][13]);
        self::assertStringEndsWith('page-1.png', $runner->calls[1]['command'][1]);
        self::assertStringEndsWith('page-2.png', $runner->calls[2]['command'][1]);
        self::assertCount(1, $pdfs->inspected);
        self::assertStringEndsWith('/input.pdf', $pdfs->inspected[0][0]);
        self::assertSame(3, $pdfs->inspected[0][1]);
        self::assertSame([], glob($this->work . '/nowo-dx-*') ?: []);
    }

    public function testALargePageIsRenderedAtALowerResolution(): void
    {
        $runner = new FakeCommandRunner([new CommandResult(0, '')]);
        $pdfs   = new FakePdfInspector(new PdfFacts(1, [[2000.0, 1000.0]]));

        try {
            $this->engine($runner, pdfs: $pdfs)->extract(Fixture::input('receipt.txt', 'application/pdf'), new ReceiptType());
        } catch (EngineDeclinedException) {
        }

        // 2000 pt = 27.8 in; √40 000 000 px / 27.8 in = 227 dpi → at most 6306 × 6306 pixels.
        self::assertSame(['-r', '227', '-gray', '-png', '-f', '1', '-l', '3', '-W', '6306', '-H', '6306'], array_slice($runner->calls[0]['command'], 1, 12));
    }

    public function testAPageTooLargeEvenAtTheLowestResolutionIsRefused(): void
    {
        $runner = new FakeCommandRunner();
        $pdfs   = new FakePdfInspector(new PdfFacts(1, [[7200.0, 7200.0]]));

        $this->assertFails('too_large', $this->engine($runner, pdfs: $pdfs), Fixture::input('receipt.txt', 'application/pdf'));
        self::assertSame([], $runner->calls);
    }

    public function testAPdfWithoutKnownPageSizesIsRefused(): void
    {
        $runner = new FakeCommandRunner();

        $this->assertFails('unreadable', $this->engine($runner, pdfs: new FakePdfInspector(null)), Fixture::input('receipt.txt', 'application/pdf'));
        $this->assertFails('unreadable', $this->engine($runner, pdfs: new FakePdfInspector(new PdfFacts(1))), Fixture::input('receipt.txt', 'application/pdf'));
        self::assertSame([], $runner->calls);
    }

    public function testTheTextConfidenceIsUnknownWithoutWordConfidences(): void
    {
        $runner = new FakeCommandRunner([new CommandResult(0, self::tsv($this->receipt(), -1))]);

        self::assertNull($this->engine($runner)->extract($this->png(10, 10), new ReceiptType())->textConfidence);
    }

    public function testRebuildsTextFromTsvRows(): void
    {
        $tsv = "level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext\r\n"
            . "5\t1\t1\t1\t1\t1\t0\t0\t1\t1\t96\tHello\r\n"
            . "5\t1\t1\t1\t1\t2\t0\t0\t1\t1\t-1\t \r\n"
            . "5\t1\t1\t1\t1\t3\t0\t0\t1\t1\tx\tworld\r\n"
            . "5\t1\t2\t1\t1\t1\t0\t0\t1\t1\t150\tAgain\n"
            . "short\trow\n"
            . "4\t1\t2\t1\t1\t0\t0\t0\t1\t1\t-1\tignored\n";

        self::assertSame(["Hello world\nAgain", [96.0, 150.0]], TesseractEngine::words($tsv));
        self::assertSame(['', []], TesseractEngine::words(''));
    }

    public function testTheTextConfidenceIsCappedAtOne(): void
    {
        $runner = new FakeCommandRunner([new CommandResult(0, self::tsv($this->receipt(), 150))]);

        self::assertSame(1.0, $this->engine($runner)->extract($this->png(10, 10), new ReceiptType())->textConfidence);
    }

    public function testDeclinesWhenTheOcrFindsAlmostNothing(): void
    {
        $this->expectException(EngineDeclinedException::class);

        $this->engine(new FakeCommandRunner([new CommandResult(0, self::tsv('- .'))]))->extract($this->png(10, 10), new ReceiptType());
    }

    public function testDeclinesAPdfThatRendersNoPages(): void
    {
        $this->expectException(EngineDeclinedException::class);

        $this->engine(new FakeCommandRunner([new CommandResult(0, '')]))->extract(Fixture::input('receipt.txt', 'application/pdf'), new ReceiptType());
    }

    public function testTimeoutOfTesseractFails(): void
    {
        $this->assertFails('timeout', $this->engine(new FakeCommandRunner([new CommandResult(null, '', true)])), $this->png(10, 10));
    }

    public function testNonZeroExitOfTesseractFails(): void
    {
        $this->assertFails('process', $this->engine(new FakeCommandRunner([new CommandResult(2, 'x')])), $this->png(10, 10));
    }

    public function testRenderFailureOfAPdfFails(): void
    {
        $this->assertFails('process', $this->engine(new FakeCommandRunner([new CommandResult(1, '')])), Fixture::input('receipt.txt', 'application/pdf'));
    }

    public function testUnwritableWorkDirectoryIsTransient(): void
    {
        $blocker = sys_get_temp_dir() . '/dx-ocrfile-' . bin2hex(random_bytes(6));
        file_put_contents($blocker, 'x');
        $engine = new TesseractEngine(new FakeCommandRunner(), new TempFiles($blocker . '/sub'), new FakePdfInspector(), '/bin/sh', '/bin/sh');

        try {
            $engine->extract($this->png(10, 10), new ReceiptType());
            self::fail('expected failure');
        } catch (EngineFailedException $e) {
            self::assertSame('work_dir', $e->reason);
            self::assertTrue($e->transient);
        } finally {
            unlink($blocker);
        }
    }
}
