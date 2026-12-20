<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine;

use Closure;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfFacts;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\PopplerPageRenderer;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandResult;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakePdfInspector;
use Nowo\DocumentExtractKitBundle\Tests\Support\Files;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use function array_slice;
use function end;
use function file_put_contents;
use function glob;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;

/**
 * PDF pages as PNG through a scripted `pdftoppm`: resolution lowered to the pixel limit, page cap, colour render,
 * failures with static reasons and the private directory removed afterwards.
 */
#[CoversClass(PopplerPageRenderer::class)]
final class PopplerPageRendererTest extends TestCase
{
    private string $work;

    private Files $files;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/nowo-dx-render-' . uniqid();
        mkdir($this->work, 0o700, true);
        $this->files = new Files();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->work);
        $this->files->cleanUp();
    }

    public function testRendersEachPageAsPngInOrder(): void
    {
        $runner = new FakeCommandRunner([static function (array $command): CommandResult {
            $prefix = (string) end($command);
            file_put_contents($prefix . '-2.png', 'PNG2');
            file_put_contents($prefix . '-1.png', 'PNG1');

            return new CommandResult(0, '');
        }]);
        $renderer = new PopplerPageRenderer($runner, new TempFiles($this->work), new FakePdfInspector(new PdfFacts(2, [[595.0, 842.0]])), '/bin/sh', 30.0, 10.0, 300, 40);

        self::assertTrue($renderer->available());
        self::assertSame(['PNG1', 'PNG2'], $renderer->renderPng($this->files->pdf(2), 3));
        $command = $runner->calls[0]['command'];
        self::assertSame(['/bin/sh', '-r', '300', '-png', '-f', '1', '-l', '3'], array_slice($command, 0, 8));
        self::assertNotContains('-gray', $command, 'colour pages for the vision model');
        self::assertSame(30.0, $runner->calls[0]['timeout']);
        self::assertSame(10.0, $runner->calls[0]['idle']);
        self::assertSame([], glob($this->work . '/*') ?: [], 'the private directory is removed');
    }

    public function testLowersTheResolutionToThePixelLimitAndCapsPagesAtOne(): void
    {
        $runner = new FakeCommandRunner([static function (array $command): CommandResult {
            file_put_contents(end($command) . '-1.png', 'PNG');

            return new CommandResult(0, '');
        }]);
        $renderer = new PopplerPageRenderer($runner, new TempFiles($this->work), new FakePdfInspector(new PdfFacts(1, [[1440.0, 1440.0]])), '/bin/sh', 30.0, 10.0, 300, 4);

        self::assertSame(['PNG'], $renderer->renderPng($this->files->pdf(), 0));
        $command = $runner->calls[0]['command'];
        self::assertSame('100', $command[2], '20-inch page in 4 megapixels');
        self::assertSame(['-W', '2000', '-H', '2000'], array_slice($command, 8, 4));
        self::assertSame('1', $command[7], 'at least one page');
    }

    /**
     * @return iterable<string, array{FakePdfInspector, list<Closure(list<string>): CommandResult|CommandResult>, string, bool}>
     */
    public static function failures(): iterable
    {
        $a4 = new FakePdfInspector(new PdfFacts(1, [[595.0, 842.0]]));

        yield 'unreadable' => [new FakePdfInspector(null), [], 'unreadable', false];
        yield 'too large' => [new FakePdfInspector(new PdfFacts(1, [[72000.0, 72000.0]])), [], 'too_large', false];
        yield 'timeout' => [$a4, [new CommandResult(null, '', true)], 'timeout', false];
        yield 'process' => [$a4, [new CommandResult(1, '')], 'process', false];
        yield 'no page written' => [$a4, [new CommandResult(0, '')], 'process', false];
        yield 'empty page' => [$a4, [
            static function (array $command): CommandResult {
                $prefix = end($command);
                self::assertIsString($prefix);
                file_put_contents($prefix . '-1.png', '');

                return new CommandResult(0, '');
            },
        ], 'process', false];
    }

    /**
     * @param list<Closure(list<string>): CommandResult|CommandResult> $results
     */
    #[DataProvider('failures')]
    public function testFailsWithStaticReasons(FakePdfInspector $pdfs, array $results, string $reason, bool $transient): void
    {
        $renderer = new PopplerPageRenderer(new FakeCommandRunner($results), new TempFiles($this->work), $pdfs, '/bin/sh');

        try {
            $renderer->renderPng($this->files->pdf(), 2);
            self::fail('No failure.');
        } catch (EngineFailedException $e) {
            self::assertSame($reason, $e->reason);
            self::assertSame($transient, $e->transient);
            self::assertFalse($e->reachedProvider, 'no reservation is spent');
        }
    }

    public function testAnUnreadableCopyOrWorkDirectoryFails(): void
    {
        $renderer = new PopplerPageRenderer(new FakeCommandRunner(), new TempFiles($this->work), new FakePdfInspector(), '/no/such/pdftoppm');
        self::assertFalse($renderer->available());

        try {
            $renderer->renderPng($this->work . '/missing.pdf', 1);
            self::fail('No failure.');
        } catch (EngineFailedException $e) {
            self::assertSame('unreadable', $e->reason);
        }

        $blocked = $this->work . '/file';
        file_put_contents($blocked, 'x');
        $renderer = new PopplerPageRenderer(new FakeCommandRunner(), new TempFiles($blocked), new FakePdfInspector(), '/bin/sh');

        try {
            $renderer->renderPng($this->files->pdf(), 1);
            self::fail('No failure.');
        } catch (EngineFailedException $e) {
            self::assertSame('work_dir', $e->reason);
            self::assertTrue($e->transient);
        }
    }
}
