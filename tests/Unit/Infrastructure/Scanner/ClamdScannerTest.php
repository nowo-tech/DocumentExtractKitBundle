<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Scanner;

use Nowo\DocumentExtractKitBundle\Domain\Port\ScanVerdict;
use Nowo\DocumentExtractKitBundle\Infrastructure\Scanner\ClamdScanner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

use function dirname;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function sha1;
use function str_contains;
use function str_repeat;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_server;
use function strlen;
use function substr;

use const PHP_BINARY;

/**
 * INSTREAM scanning against a fake clamd child process on a Unix socket (no real daemon, no network).
 */
#[CoversClass(ClamdScanner::class)]
final class ClamdScannerTest extends TestCase
{
    private string $dir;

    /** @var list<Process> */
    private array $processes = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/dx-clamd-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop(0);
        }
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    /**
     * Starts the fake daemon and waits until it listens; returns the DSN.
     */
    private function daemon(string $mode): string
    {
        $socket  = $this->dir . '/clamd.sock';
        $process = new Process([PHP_BINARY, dirname(__DIR__, 3) . '/Fixtures/bin/fake-clamd.php', 'unix://' . $socket, $mode, $this->dir . '/report'], null, null, null, 30.0);
        $process->start();
        $this->processes[] = $process;
        $process->waitUntil(static fn (string $type, string $buffer): bool => str_contains($buffer, 'ready'));

        return 'unix://' . $socket;
    }

    private function file(string $content): string
    {
        $path = $this->dir . '/sample.bin';
        file_put_contents($path, $content);

        return $path;
    }

    public function testCleanAnswerIsClean(): void
    {
        $dsn = $this->daemon('ok');

        self::assertSame(ScanVerdict::Clean, (new ClamdScanner($dsn, 2.0, 5))->scan($this->file('hello clamd')));
        self::assertSame("zINSTREAM\0|" . sha1('hello clamd'), file_get_contents($this->dir . '/report'));
    }

    public function testLargeFilesAreStreamedInChunksIntact(): void
    {
        $dsn     = $this->daemon('ok');
        $content = str_repeat('0123456789abcdef', 20000); // 320000 bytes, five chunks

        self::assertSame(ScanVerdict::Clean, (new ClamdScanner($dsn, 2.0, 5))->scan($this->file($content)));
        self::assertSame("zINSTREAM\0|" . sha1($content), file_get_contents($this->dir . '/report'));
    }

    public function testFoundAnswerIsInfected(): void
    {
        $dsn = $this->daemon('found');

        self::assertSame(ScanVerdict::Infected, (new ClamdScanner($dsn, 2.0, 5))->scan($this->file('X5O!P%@AP')));
    }

    public function testAnyOtherAnswerIsAnError(): void
    {
        $dsn = $this->daemon('error');

        self::assertSame(ScanVerdict::Error, (new ClamdScanner($dsn, 2.0, 5))->scan($this->file('data')));
    }

    public function testNoAnswerIsAnError(): void
    {
        $dsn = $this->daemon('silent');

        self::assertSame(ScanVerdict::Error, (new ClamdScanner($dsn, 2.0, 5))->scan($this->file('data')));
    }

    public function testDaemonHangingUpIsAnError(): void
    {
        $dsn = $this->daemon('close');

        self::assertSame(ScanVerdict::Error, (new ClamdScanner($dsn, 2.0, 5))->scan($this->file(str_repeat('x', 3000000))));
    }

    public function testDaemonHangingUpOnASmallFileIsAnError(): void
    {
        $dsn = $this->daemon('close');

        self::assertSame(ScanVerdict::Error, (new ClamdScanner($dsn, 2.0, 5))->scan($this->file('tiny')));
    }

    public function testUnreachableDaemonFailsClosed(): void
    {
        self::assertSame(ScanVerdict::Error, (new ClamdScanner('unix://' . $this->dir . '/missing.sock', 0.5, 1))->scan($this->file('data')));
    }

    public function testUnreadableFileIsAnErrorWithoutConnecting(): void
    {
        self::assertSame(ScanVerdict::Error, (new ClamdScanner('unix://' . $this->dir . '/missing.sock'))->scan($this->dir . '/does-not-exist'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function dsns(): iterable
    {
        yield 'unix' => ['unix:///run/clamav/clamd.ctl', true];
        yield 'tcp' => ['tcp://clamav:3310', true];
        yield 'tcp, IPv6' => ['tcp://[::1]:3310', true];
        yield 'highest port' => ['tcp://clamav:65535', true];
        yield 'port above the highest' => ['tcp://clamav:65536', false];
        yield 'five digit port' => ['tcp://clamav:99999', false];
        yield 'tcp without a host' => ['tcp://', false];
        yield 'empty' => ['', false];
        yield 'no scheme' => ['clamav:3310', false];
        yield 'other scheme' => ['udp://clamav:3310', false];
    }

    #[DataProvider('dsns')]
    public function testTheDsnRule(string $dsn, bool $allowed): void
    {
        self::assertSame($allowed, ClamdScanner::allows($dsn));
    }

    /**
     * PHP would connect with these values: a bare address means tcp, and a port above 65535 may wrap around.
     */
    public function testADsnThatIsNotAllowedFailsClosedWithoutConnecting(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $address = (string) stream_socket_get_name($server, false);
        $port    = (int) substr($address, strlen('127.0.0.1:'));

        foreach ([$address, 'tcp://127.0.0.1:' . ($port + 65536), ''] as $dsn) {
            self::assertSame(ScanVerdict::Error, (new ClamdScanner($dsn, 0.5, 1))->scan($this->file('data')), $dsn);
            self::assertFalse(@stream_socket_accept($server, 0.0), $dsn . ' was connected to');
        }
        fclose($server);
    }
}
