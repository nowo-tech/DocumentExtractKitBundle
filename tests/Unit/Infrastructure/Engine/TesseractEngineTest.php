<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Type\ReceiptType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\TesseractEngine;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandResult;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_slice;
use function file_get_contents;
use function file_put_contents;
use function glob;

/**
 * Local OCR over scripted `tesseract` and `pdftoppm`.
 */
#[CoversClass(TesseractEngine::class)]
final class TesseractEngineTest extends TestCase
{
    private string $work;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/dx-ocr-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        @rmdir($this->work);
    }

    private function engine(FakeCommandRunner $runner, string $tesseract = '/bin/sh', string $pdftoppm = '/bin/sh'): TesseractEngine
    {
        return new TesseractEngine($runner, new TempFiles($this->work), $tesseract, $pdftoppm, 'spa+eng', 20.0, 10.0, 3);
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

    public function testOcrOfAnImage(): void
    {
        $text   = (string) file_get_contents(Fixture::path('receipt.txt'));
        $runner = new FakeCommandRunner([new CommandResult(0, "  {$text}\n\n")]);

        $candidate = $this->engine($runner)->extract(Fixture::input('receipt.txt', 'image/png', 1), new ReceiptType());

        self::assertSame(trim($text), $candidate->text);
        self::assertSame(0.5, $candidate->defaultConfidence);
        self::assertSame(1, $candidate->usage->pages);
        self::assertSame('2.15', $candidate->fields['total']);
        self::assertCount(1, $runner->calls);
        $command = $runner->calls[0]['command'];
        self::assertSame('/bin/sh', $command[0]);
        self::assertStringEndsWith('/input.png', $command[1]);
        self::assertSame(['stdout', '-l', 'spa+eng', '--psm', '6'], array_slice($command, 2));
        self::assertSame(20.0, $runner->calls[0]['timeout']);
        self::assertSame(10.0, $runner->calls[0]['idle']);
        self::assertSame([], glob($this->work . '/dx-*') ?: []);
    }

    public function testPdfPagesAreRenderedThenReadInOrder(): void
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
            new CommandResult(0, 'First page text 12345'),
            new CommandResult(0, 'Second page text 67890'),
        ]);

        $candidate = $this->engine($runner)->extract(Fixture::input('receipt.txt', 'application/pdf', 2), new ReceiptType());

        self::assertSame("First page text 12345\n\f\nSecond page text 67890", $candidate->text);
        self::assertSame(2, $candidate->usage->pages);
        self::assertCount(3, $runner->calls);
        self::assertSame(['-r', '300', '-gray', '-png', '-f', '1', '-l', '3'], array_slice($runner->calls[0]['command'], 1, 8));
        self::assertStringEndsWith('page-1.png', $runner->calls[1]['command'][1]);
        self::assertStringEndsWith('page-2.png', $runner->calls[2]['command'][1]);
        self::assertSame([], glob($this->work . '/dx-*') ?: []);
    }

    public function testDeclinesWhenTheOcrFindsAlmostNothing(): void
    {
        $this->expectException(EngineDeclinedException::class);

        $this->engine(new FakeCommandRunner([new CommandResult(0, '  - .  ')]))->extract(Fixture::input('receipt.txt', 'image/jpeg'), new ReceiptType());
    }

    public function testDeclinesAPdfThatRendersNoPages(): void
    {
        $this->expectException(EngineDeclinedException::class);

        $this->engine(new FakeCommandRunner([new CommandResult(0, '')]))->extract(Fixture::input('receipt.txt', 'application/pdf'), new ReceiptType());
    }

    public function testTimeoutOfTesseractFails(): void
    {
        try {
            $this->engine(new FakeCommandRunner([new CommandResult(null, '', true)]))->extract(Fixture::input('receipt.txt', 'image/png'), new ReceiptType());
            self::fail('expected failure');
        } catch (EngineFailedException $e) {
            self::assertSame('timeout', $e->reason);
            self::assertFalse($e->transient);
        }
    }

    public function testNonZeroExitOfTesseractFails(): void
    {
        try {
            $this->engine(new FakeCommandRunner([new CommandResult(2, 'x')]))->extract(Fixture::input('receipt.txt', 'image/png'), new ReceiptType());
            self::fail('expected failure');
        } catch (EngineFailedException $e) {
            self::assertSame('process', $e->reason);
        }
    }

    public function testRenderFailureOfAPdfFails(): void
    {
        try {
            $this->engine(new FakeCommandRunner([new CommandResult(1, '')]))->extract(Fixture::input('receipt.txt', 'application/pdf'), new ReceiptType());
            self::fail('expected failure');
        } catch (EngineFailedException $e) {
            self::assertSame('process', $e->reason);
        }
    }

    public function testUnwritableWorkDirectoryIsTransient(): void
    {
        $blocker = sys_get_temp_dir() . '/dx-ocrfile-' . bin2hex(random_bytes(6));
        file_put_contents($blocker, 'x');
        $engine = new TesseractEngine(new FakeCommandRunner(), new TempFiles($blocker . '/sub'), '/bin/sh', '/bin/sh');

        try {
            $engine->extract(Fixture::input('receipt.txt', 'image/png'), new ReceiptType());
            self::fail('expected failure');
        } catch (EngineFailedException $e) {
            self::assertSame('work_dir', $e->reason);
            self::assertTrue($e->transient);
        } finally {
            unlink($blocker);
        }
    }
}
