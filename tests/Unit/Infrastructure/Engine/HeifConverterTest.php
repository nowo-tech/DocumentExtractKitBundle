<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine;

use Closure;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Support\PngImage;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\HeifConverter;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandResult;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use function array_slice;
use function chmod;
use function dirname;
use function end;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function implode;
use function mkdir;
use function pack;
use function str_repeat;
use function strlen;
use function symlink;
use function sys_get_temp_dir;
use function uniqid;

/**
 * HEIC / HEIF to PNG through scripted libheif programs: always under prlimit (address space, CPU, file size), from an
 * argument list, in a private directory removed afterwards; header and size checks before decoding; the output checked
 * by magic bytes and IHDR; every failure a static reason and never a fallback.
 */
#[CoversClass(HeifConverter::class)]
#[CoversClass(PngImage::class)]
final class HeifConverterTest extends TestCase
{
    private const INFO = "MIME type: image/heic\nmain brand: heic\n\nimage: 64x48 (id=1), primary\n  colorspace: YCbCr, 4:2:0\n";

    private string $work;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/nowo-dx-heif-' . uniqid();
        mkdir($this->work . '/scratch', 0o700, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->work);
    }

    public function testConvertsThePrimaryImageUnderPrlimitInAPrivateDirectory(): void
    {
        $runner = new FakeCommandRunner([new CommandResult(0, self::INFO), self::writes(self::png(64, 48))]);

        $png = $this->converter($runner)->toPng($this->heic());

        self::assertSame(self::png(64, 48), $png);
        [$info, $convert] = [$runner->calls[0]['command'], $runner->calls[1]['command']];
        self::assertSame(['/bin/sh', '--as=1073741824', '--cpu=30', '--fsize=' . (40 * 8_000_000 + 1_048_576), '--'], array_slice($info, 0, 5));
        self::assertSame('/bin/true', $info[5]);
        self::assertStringEndsWith('/input.heic', $info[6]);
        self::assertSame(['/bin/sh', '--as=1073741824', '--cpu=30'], array_slice($convert, 0, 3));
        self::assertSame(['/bin/echo', $info[6], dirname($info[6]) . '/out.png'], array_slice($convert, 5));
        self::assertMatchesRegularExpression('#/nowo-dx-[0-9a-f]{16}/input\.heic\z#', $info[6], 'a private directory with an unpredictable name');
        self::assertSame([12.0, 12.0], [$runner->calls[1]['timeout'], $runner->calls[1]['idle']]);
        self::assertSame([], glob($this->work . '/scratch/*') ?: [], 'the private directory is removed');
    }

    public function testIsUnavailableWithoutAnyOfItsPrograms(): void
    {
        foreach ([['/missing', '/bin/echo', '/bin/sh'], ['/bin/true', '/missing', '/bin/sh'], ['/bin/true', '/bin/echo', '/missing']] as [$info, $convert, $prlimit]) {
            $converter = new HeifConverter(new FakeCommandRunner(), new TempFiles($this->work . '/scratch'), $info, $convert, $prlimit);
            self::assertFalse($converter->available());
            self::assertNull($converter->version());
            self::assertSame('unavailable', $this->reason(fn (): string => $converter->toPng($this->heic())));
        }
    }

    public function testReportsTheLibheifVersionAndGatesOnTheMinimum(): void
    {
        $runner = new FakeCommandRunner([new CommandResult(0, "1.19.8\nlibheif: 1.19.8\n")]);
        self::assertSame('1.19.8', $this->converter($runner)->version());
        self::assertSame(['/bin/echo', '--version'], array_slice($runner->calls[0]['command'], 5));

        self::assertNull($this->converter(new FakeCommandRunner([new CommandResult(1, '')]))->version());
        self::assertNull($this->converter(new FakeCommandRunner([new CommandResult(0, 'no version here')]))->version());
        // ZNT-L1: only the number next to `libheif` counts, never the first x.y.z of some other program.
        self::assertNull($this->converter(new FakeCommandRunner([new CommandResult(0, "echo (GNU coreutils) 9.4\nrelease 0.10.0\n")]))->version());
        self::assertNull($this->converter(new FakeCommandRunner([new CommandResult(0, "1.22.1\n")]))->version(), 'a bare number is not enough');
        self::assertNull($this->converter(new FakeCommandRunner([new CommandResult(0, "libheif\n1.22.1\n")]))->version(), 'the number must be on the same line');
        self::assertSame('1.22.1', $this->converter(new FakeCommandRunner([new CommandResult(0, "plugin path: /usr/lib/x 3.4.5\nlibheif version: 1.22.1\n")]))->version());
        self::assertSame('1.17.6', $this->converter(new FakeCommandRunner([new CommandResult(0, "1.17.6\nLibHeif: 1.17.6\n")]))->version());

        $minimum = $this->converter(new FakeCommandRunner(), '1.22.0');
        self::assertTrue($minimum->meetsMinimum('1.23.7'));
        self::assertTrue($minimum->meetsMinimum('1.22.0'));
        self::assertFalse($minimum->meetsMinimum('1.21.2'));
        self::assertFalse($minimum->meetsMinimum('1.19.8'));
        self::assertFalse($minimum->meetsMinimum(null), 'an unknown version is refused');
        self::assertTrue($this->converter(new FakeCommandRunner())->meetsMinimum(null), 'no minimum set');

        $old = $this->converter(new FakeCommandRunner([new CommandResult(0, 'libheif: 1.21.2')]), '1.22.0');
        self::assertSame('unavailable', $this->reason(fn (): string => $old->toPng($this->heic())));

        $runner = new FakeCommandRunner([new CommandResult(0, "1.22.1\nlibheif: 1.22.1\n"), new CommandResult(0, self::INFO), self::writes(self::png(64, 48))]);
        self::assertSame(self::png(64, 48), $this->converter($runner, '1.22.0')->toPng($this->heic()), 'checked on every conversion');
    }

    public function testRefusesFilesThatAreNotHeifOrTooLargeBeforeRunningAnything(): void
    {
        $runner    = new FakeCommandRunner();
        $converter = $this->converter($runner, maxBytes: 2048);

        self::assertSame('unreadable', $this->reason(fn (): string => $converter->toPng($this->work . '/missing.heic')));
        self::assertSame('unreadable', $this->reason(fn (): string => $converter->toPng($this->file('empty.heic', ''))));
        self::assertSame('unreadable', $this->reason(fn (): string => $converter->toPng($this->file('fake.heic', self::png(1, 1)))));
        self::assertSame('unreadable', $this->reason(fn (): string => $converter->toPng($this->file('nosize.heic', self::ftyp('heic') . str_repeat("\0", 64)))), 'no declared size');
        self::assertSame('too_large', $this->reason(fn (): string => $converter->toPng($this->heic(9000, 9000))), 'a declared size above the cap');
        self::assertSame('too_large', $this->reason(fn (): string => $converter->toPng($this->file('two.heic', self::ftyp('heic') . self::ispe(64, 48) . self::ispe(40000, 1)))), 'every declared size counts');
        self::assertSame('too_large', $this->reason(fn (): string => $converter->toPng($this->file('big.heic', self::ftyp('heic') . str_repeat("\0", 4096)))));
        self::assertSame([], $runner->calls, 'nothing decoded or even parsed by a program');
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function headers(): iterable
    {
        yield 'major heic' => [self::ftyp('heic'), true];
        yield 'compatible mif1' => [self::ftyp('avif', ['mif1']), true];
        yield 'sequence msf1' => [self::ftyp('isom', ['msf1']), true];
        yield 'brand only as minor version' => [pack('N', 16) . 'ftypisomheic', false];
        yield 'other brands' => [self::ftyp('isom', ['mp41']), false];
        yield 'no ftyp' => [pack('N', 16) . 'moovheic0000', false];
        yield 'short' => ['ftyp', false];
        yield 'box smaller than its header' => [pack('N', 8) . 'ftypheic00000000', false];
        yield 'box longer than the file' => [pack('N', 64) . 'ftypheic00000000', false];
        yield 'box absurdly long' => [pack('N', 300) . 'ftypheic' . str_repeat('0', 300), false];
    }

    #[DataProvider('headers')]
    public function testRecognisesHeifBrandsFromTheFtypBox(string $bytes, bool $heif): void
    {
        self::assertSame($heif, HeifConverter::isHeif($bytes));
    }

    /**
     * @return iterable<string, array{list<Closure(list<string>): CommandResult|CommandResult>, string, bool}>
     */
    public static function failures(): iterable
    {
        yield 'heif-info timeout' => [[new CommandResult(null, '', true)], 'timeout', true];
        yield 'heif-info refuses (libheif limit, truncated file)' => [[new CommandResult(1, '')], 'unreadable', false];
        yield 'no primary image' => [[new CommandResult(0, "image: 64x48 (id=1)\n")], 'unreadable', false];
        yield 'zero size' => [[new CommandResult(0, "image: 0x48 (id=1), primary\n")], 'unreadable', false];
        yield 'above the pixel cap' => [[new CommandResult(0, "image: 9000x9000 (id=1), primary\n")], 'too_large', false];
        yield 'above the side cap' => [[new CommandResult(0, "image: 40000x1 (id=1), primary\n")], 'too_large', false];
        yield 'heif-convert timeout' => [[new CommandResult(0, self::INFO), new CommandResult(null, '', true)], 'timeout', true];
        yield 'heif-convert fails' => [[new CommandResult(0, self::INFO), new CommandResult(1, '')], 'process', false];
        yield 'killed by the file size cap' => [[new CommandResult(0, self::INFO), new CommandResult(153, '')], 'process', false];
        yield 'no output file' => [[new CommandResult(0, self::INFO), new CommandResult(0, '')], 'process', false];
        yield 'output is a link' => [[new CommandResult(0, self::INFO), static function (array $command): CommandResult {
            symlink('/etc/hostname', self::last($command));

            return new CommandResult(0, '');
        }], 'process', false];
        yield 'output above the cap' => [[new CommandResult(0, self::INFO), self::writes(self::png(64, 48) . str_repeat("\0", 9_100_000))], 'too_large', false];
        yield 'output is not a PNG' => [[new CommandResult(0, self::INFO), self::writes("\xFF\xD8\xFFjpeg")], 'unreadable', false];
        yield 'PNG without IHDR' => [[new CommandResult(0, self::INFO), self::writes(HeifConverter::PNG_MAGIC . pack('N', 13) . 'IDAT' . str_repeat("\0", 13))], 'unreadable', false];
        yield 'PNG above the pixel cap' => [[new CommandResult(0, self::INFO), self::writes(self::png(9000, 9000))], 'too_large', false];
    }

    /**
     * @param list<Closure(list<string>): CommandResult|CommandResult> $results
     */
    #[DataProvider('failures')]
    public function testEveryFailureIsAStaticReasonAndLeavesNothingBehind(array $results, string $reason, bool $transient): void
    {
        $converter = $this->converter(new FakeCommandRunner($results), maxMegapixels: 1);

        try {
            $converter->toPng($this->heic());
            self::fail('Expected a failure.');
        } catch (EngineFailedException $e) {
            self::assertSame([$reason, $transient, false], [$e->reason, $e->transient, $e->reachedProvider]);
            self::assertNull($e->getPrevious());
        }
        self::assertSame([], glob($this->work . '/scratch/*') ?: []);
    }

    public function testAWorkDirectoryThatCannotBeUsedIsTransient(): void
    {
        mkdir($this->work . '/open', 0o777);
        chmod($this->work . '/open', 0o777);
        $converter = new HeifConverter(new FakeCommandRunner(), new TempFiles($this->work . '/open'), '/bin/true', '/bin/echo', '/bin/sh');

        try {
            $converter->toPng($this->heic());
            self::fail('Expected a failure.');
        } catch (EngineFailedException $e) {
            self::assertSame(['work_dir', true], [$e->reason, $e->transient]);
        }
    }

    public function testTheRealFixturesPassTheHeaderCheck(): void
    {
        foreach (['heic-small.heic', 'heic-oversized.heic', 'heic-truncated.heic'] as $fixture) {
            self::assertTrue(HeifConverter::isHeif((string) file_get_contents(__DIR__ . '/../../../Fixtures/Files/' . $fixture)), $fixture);
        }
        self::assertSame([[64, 64]], HeifConverter::declaredSizes((string) file_get_contents(__DIR__ . '/../../../Fixtures/Files/heic-small.heic')), 'the coded size, before the crop');
        self::assertSame([[9000, 9000]], HeifConverter::declaredSizes((string) file_get_contents(__DIR__ . '/../../../Fixtures/Files/heic-oversized.heic')));
        self::assertSame([], HeifConverter::declaredSizes((string) file_get_contents(__DIR__ . '/../../../Fixtures/Files/heic-truncated.heic')));
    }

    public function testReadsDeclaredSizesFromWellFormedIspeBoxesOnly(): void
    {
        self::assertSame([[3, 4], [5, 6]], HeifConverter::declaredSizes('xxxx' . self::ispe(3, 4) . 'ispe' . self::ispe(5, 6)));
        self::assertSame([], HeifConverter::declaredSizes('ispe' . pack('N', 21) . 'ispe' . str_repeat("\0", 12)), 'wrong box size');
        self::assertSame([], HeifConverter::declaredSizes(pack('N', 20) . 'ispe' . "\0\0\0\0" . pack('N', 3)), 'cut short');
    }

    /**
     * The last argument of a command (its output path).
     *
     * @param array<array-key, mixed> $command
     */
    private static function last(array $command): string
    {
        $last = end($command);
        self::assertIsString($last);

        return $last;
    }

    /**
     * @param Closure(): mixed $call
     */
    private function reason(Closure $call): string
    {
        try {
            $call();
        } catch (EngineFailedException $e) {
            return $e->reason;
        }
        self::fail('Expected a failure.');
    }

    private function converter(FakeCommandRunner $runner, ?string $minLibheif = null, int $maxBytes = 52428800, int $maxMegapixels = 40): HeifConverter
    {
        return new HeifConverter($runner, new TempFiles($this->work . '/scratch'), '/bin/true', '/bin/echo', '/bin/sh', 12.0, $maxMegapixels, $maxBytes, 1073741824, 30, $minLibheif);
    }

    /**
     * @return Closure(list<string>): CommandResult a heif-convert that writes `$bytes` to its output path
     */
    private static function writes(string $bytes): Closure
    {
        return static function (array $command) use ($bytes): CommandResult {
            file_put_contents(self::last($command), $bytes);

            return new CommandResult(0, '');
        };
    }

    private function heic(int $width = 64, int $height = 48): string
    {
        return $this->file('photo.heic', self::ftyp('heic', ['mif1']) . self::ispe($width, $height) . str_repeat("\0", 64));
    }

    private static function ispe(int $width, int $height): string
    {
        return pack('N', 20) . 'ispe' . "\0\0\0\0" . pack('NN', $width, $height);
    }

    private function file(string $name, string $bytes): string
    {
        file_put_contents($this->work . '/' . $name, $bytes);

        return $this->work . '/' . $name;
    }

    /**
     * @param list<string> $compatible
     */
    private static function ftyp(string $major, array $compatible = []): string
    {
        $body = $major . "\0\0\0\0" . implode('', $compatible);

        return pack('N', 8 + strlen($body)) . 'ftyp' . $body;
    }

    private static function png(int $width, int $height): string
    {
        return HeifConverter::PNG_MAGIC . pack('N', 13) . 'IHDR' . pack('NN', $width, $height) . "\x08\x02\0\0\0" . 'CRC0';
    }
}
