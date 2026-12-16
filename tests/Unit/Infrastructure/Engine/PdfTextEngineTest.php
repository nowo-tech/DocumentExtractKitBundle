<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Type\ReceiptType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\PdfTextEngine;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandResult;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_slice;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function is_dir;

/**
 * The born-digital PDF engine over a scripted `pdftotext`.
 */
#[CoversClass(PdfTextEngine::class)]
final class PdfTextEngineTest extends TestCase
{
    private string $work;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/dx-pdf-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->work . '/*') ?: [] as $leftover) {
            @rmdir($leftover);
        }
        @rmdir($this->work);
    }

    private function engine(FakeCommandRunner $runner, string $binary = '/bin/sh'): PdfTextEngine
    {
        return new PdfTextEngine($runner, new TempFiles($this->work), $binary, 12.0, 6.0);
    }

    public function testDescribesItself(): void
    {
        $engine = $this->engine(new FakeCommandRunner());
        $tenant = new TenantId('acme');
        $input  = Fixture::input('receipt.txt', 'application/pdf', 3);

        self::assertSame('pdf_text', $engine->name());
        self::assertSame(EngineKind::Parser, $engine->kind());
        self::assertTrue($engine->isAvailable($tenant));
        self::assertFalse($this->engine(new FakeCommandRunner(), '/nonexistent/pdftotext')->isAvailable($tenant));
        self::assertNull($engine->region($tenant));
        self::assertNull($engine->retention($tenant));
        self::assertFalse($engine->meteredByHost());
        self::assertNull($engine->model($tenant));
        self::assertSame(0, $engine->estimate($input, new ReceiptType())->pages);
    }

    public function testSupportsOnlyPdfs(): void
    {
        $engine = $this->engine(new FakeCommandRunner());

        self::assertTrue($engine->supports(Fixture::input('receipt.txt', 'application/pdf'), new ReceiptType()));
        self::assertFalse($engine->supports(Fixture::input('receipt.txt', 'image/png'), new ReceiptType()));
    }

    public function testExtractsTextLayerAndHandsTheTextOn(): void
    {
        $text   = (string) file_get_contents(Fixture::path('receipt.txt'));
        $runner = new FakeCommandRunner([new CommandResult(0, $text)]);

        $candidate = $this->engine($runner)->extract(Fixture::input('receipt.txt', 'application/pdf'), new ReceiptType());

        self::assertSame($text, $candidate->text);
        self::assertSame(0.6, $candidate->defaultConfidence);
        self::assertSame(1, $candidate->usage->pages);
        self::assertSame('2.15', $candidate->fields['total']);
        self::assertSame('card', $candidate->fields['payment_method']);
        self::assertCount(1, $runner->calls);
        self::assertSame(['-layout', '-enc', 'UTF-8', '-q'], array_slice($runner->calls[0]['command'], 1, 4));
        self::assertSame('-', $runner->calls[0]['command'][6]);
        self::assertSame(12.0, $runner->calls[0]['timeout']);
        self::assertSame(6.0, $runner->calls[0]['idle']);
        self::assertSame([], glob($this->work . '/dx-*') ?: [], 'the private directory is removed');
    }

    public function testReceivesTheDocumentBytesInAPrivateFile(): void
    {
        $seen   = null;
        $runner = new FakeCommandRunner([static function (array $command) use (&$seen): CommandResult {
            $seen = file_get_contents($command[5]);

            return new CommandResult(0, str_repeat('letters and digits 123 ', 5));
        }]);

        $this->engine($runner)->extract(Fixture::input('receipt.txt', 'application/pdf'), new ReceiptType());

        self::assertSame(file_get_contents(Fixture::path('receipt.txt')), $seen);
    }

    public function testDeclinesAScanWithTooLittleText(): void
    {
        $runner = new FakeCommandRunner([new CommandResult(0, str_repeat('a', 79))]);

        $this->expectException(EngineDeclinedException::class);

        // 2 pages need 80 letters or digits.
        $this->engine($runner)->extract(Fixture::input('receipt.txt', 'application/pdf', 2), new ReceiptType());
    }

    public function testTimeoutIsAFailureThatIsNotTransient(): void
    {
        try {
            $this->engine(new FakeCommandRunner([new CommandResult(null, '', true)]))->extract(Fixture::input('receipt.txt', 'application/pdf'), new ReceiptType());
            self::fail('expected failure');
        } catch (EngineFailedException $e) {
            self::assertSame('timeout', $e->reason);
            self::assertFalse($e->transient);
        }
    }

    public function testNonZeroExitIsAProcessFailure(): void
    {
        try {
            $this->engine(new FakeCommandRunner([new CommandResult(1, 'partial')]))->extract(Fixture::input('receipt.txt', 'application/pdf'), new ReceiptType());
            self::fail('expected failure');
        } catch (EngineFailedException $e) {
            self::assertSame('process', $e->reason);
            self::assertFalse($e->transient);
        }
    }

    public function testUnwritableWorkDirectoryIsATransientFailure(): void
    {
        $blocker = sys_get_temp_dir() . '/dx-file-' . bin2hex(random_bytes(6));
        file_put_contents($blocker, 'x');
        $engine = new PdfTextEngine(new FakeCommandRunner(), new TempFiles($blocker . '/sub'), '/bin/sh');

        try {
            $engine->extract(Fixture::input('receipt.txt', 'application/pdf'), new ReceiptType());
            self::fail('expected failure');
        } catch (EngineFailedException $e) {
            self::assertSame('work_dir', $e->reason);
            self::assertTrue($e->transient);
        } finally {
            unlink($blocker);
        }
        self::assertFalse(is_dir($blocker . '/sub'));
    }
}
