<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Engine;

use finfo;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\HeifConverter;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\SymfonyCommandRunner;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use function dirname;
use function glob;
use function is_executable;
use function mkdir;
use function substr;
use function sys_get_temp_dir;
use function uniqid;
use function unpack;

use const FILEINFO_MIME_TYPE;

/**
 * The real libheif programs (`heif-info`, `heif-convert`) under the real `prlimit` on the fixtures of
 * tests/Fixtures/Generators/heic_fixtures.py: a valid file becomes a PNG of the same size, a file whose `ispe` box
 * claims 81 megapixels is refused before decoding, a truncated file is unreadable; the private directory is gone
 * afterwards. The converter keeps the default `min_libheif` (ZNT-M1). Skipped when the image has no libheif programs,
 * no prlimit, or only a libheif older than the default minimum (the Ubuntu runners ship 1.17; the Alpine dev image
 * ships a current release).
 */
#[CoversClass(HeifConverter::class)]
final class HeifConverterRealTest extends TestCase
{
    private string $work;

    protected function setUp(): void
    {
        foreach (['/usr/bin/heif-info', '/usr/bin/heif-convert', '/usr/bin/prlimit'] as $program) {
            if (!is_executable($program)) {
                self::markTestSkipped($program . ' is not installed.');
            }
        }
        $this->work = sys_get_temp_dir() . '/nowo-dx-heif-real-' . uniqid();
        mkdir($this->work, 0o700, true);
        $version = $this->converter()->version();
        if (!$this->converter()->meetsMinimum($version)) {
            self::markTestSkipped('libheif ' . ($version ?? 'unknown') . ' is older than the default minimum ' . ConfigurationTree::MIN_LIBHEIF . '.');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->work)) {
            (new Filesystem())->remove($this->work);
        }
    }

    public function testConvertsTheFixtureToAPngOfTheSameSize(): void
    {
        $converter = $this->converter();
        self::assertTrue($converter->available());
        self::assertMatchesRegularExpression('/\A\d+\.\d+\.\d+\z/', (string) $converter->version());
        self::assertSame('image/heic', (new finfo(FILEINFO_MIME_TYPE))->file(self::fixture('heic-small.heic')), 'intake sniffs it as HEIC');

        $png = $converter->toPng(self::fixture('heic-small.heic'));

        self::assertStringStartsWith(HeifConverter::PNG_MAGIC, $png);
        /** @var array{1: int, 2: int} $size */
        $size = unpack('N2', substr($png, 16, 8));
        self::assertSame([64, 48], [$size[1], $size[2]]);
        self::assertSame([], glob($this->work . '/*') ?: [], 'the private directory is removed');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hostile(): iterable
    {
        yield 'ispe claims 9000 x 9000' => ['heic-oversized.heic', 'too_large'];
        yield 'truncated' => ['heic-truncated.heic', 'unreadable'];
    }

    #[DataProvider('hostile')]
    public function testRefusesHostileFilesBeforeDecoding(string $fixture, string $reason): void
    {
        try {
            $this->converter()->toPng(self::fixture($fixture));
            self::fail('Expected a refusal.');
        } catch (EngineFailedException $e) {
            self::assertSame($reason, $e->reason);
        }
        self::assertSame([], glob($this->work . '/*') ?: []);
    }

    private function converter(): HeifConverter
    {
        return new HeifConverter(new SymfonyCommandRunner(sys_get_temp_dir()), new TempFiles($this->work), '/usr/bin/heif-info', '/usr/bin/heif-convert', '/usr/bin/prlimit', 30.0, 40, 52428800, 1073741824, 30, ConfigurationTree::MIN_LIBHEIF);
    }

    private static function fixture(string $name): string
    {
        return dirname(__DIR__, 2) . '/Fixtures/Files/' . $name;
    }
}
