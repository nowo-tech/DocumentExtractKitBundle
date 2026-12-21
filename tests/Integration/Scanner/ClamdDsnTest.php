<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Scanner;

use Nowo\DocumentExtractKitBundle\Application\IntakeRequest;
use Nowo\DocumentExtractKitBundle\Application\IntakeService;
use Nowo\DocumentExtractKitBundle\Domain\Exception\IntakeRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Infrastructure\Scanner\ClamdScanner;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use Nowo\DocumentExtractKitBundle\Tests\Integration\KernelTestCase;
use Nowo\DocumentExtractKitBundle\Tests\Support\Files;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Process\Process;

use function bin2hex;
use function dirname;
use function print_r;
use function random_bytes;
use function str_contains;
use function sys_get_temp_dir;
use function unlink;

use const PHP_BINARY;

/**
 * `scanner.clamd.dsn` on a real container: the forms with an environment variable build, and the resolved value is
 * checked on every scan with the rule of a literal one.
 */
#[CoversClass(ClamdScanner::class)]
#[CoversClass(ConfigurationTree::class)]
final class ClamdDsnTest extends KernelTestCase
{
    private Files $files;

    protected function setUp(): void
    {
        $this->files = new Files();
    }

    protected function tearDown(): void
    {
        $this->files->cleanUp();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function environment(): iterable
    {
        yield 'the whole DSN' => ['%env(DX_TEST_CLAMD)%', 'unix://'];
        yield 'a part of the DSN' => ['unix://%env(DX_TEST_CLAMD)%', ''];
    }

    #[Test]
    #[DataProvider('environment')]
    public function aDsnFromTheEnvironmentIsUsed(string $dsn, string $prefix): void
    {
        $socket  = sys_get_temp_dir() . '/dx-clamd-' . bin2hex(random_bytes(6)) . '.sock';
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/bin/fake-clamd.php', 'unix://' . $socket, 'ok', $socket . '.report'], null, null, null, 30.0);
        $process->start();
        $process->waitUntil(static fn (string $type, string $buffer): bool => str_contains($buffer, 'ready'));

        try {
            $this->bootWith($dsn, ['DX_TEST_CLAMD' => $prefix . $socket]);
            $this->intake();
            self::assertFileExists($socket . '.report', 'the daemon scanned the upload');
        } finally {
            $process->stop(0);
            @unlink($socket);
            @unlink($socket . '.report');
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badValues(): iterable
    {
        yield 'empty' => ['%env(DX_TEST_CLAMD)%', ''];
        yield 'no scheme' => ['%env(DX_TEST_CLAMD)%', 'scanner-host.test.invalid:3310'];
        yield 'other scheme' => ['%env(DX_TEST_CLAMD)%', 'http://scanner-host.test.invalid'];
        yield 'port' => ['%env(DX_TEST_CLAMD)%', 'tcp://scanner-host.test.invalid:65536'];
        yield 'port in a part' => ['tcp://scanner-host.test.invalid:%env(DX_TEST_CLAMD)%', '99999'];
    }

    #[Test]
    #[DataProvider('badValues')]
    public function aBadDsnFromTheEnvironmentRefusesTheUpload(string $dsn, string $value): void
    {
        $this->bootWith($dsn, ['DX_TEST_CLAMD' => $value]);

        try {
            $this->intake();
            self::fail('an upload was accepted without a scan');
        } catch (IntakeRefusedException $refused) {
            self::assertSame(IntakeRefusedException::SCAN_FAILED, $refused->reason);
            self::assertStringNotContainsString('scanner-host', $refused->getMessage());
            self::assertNull($refused->getPrevious());
        }
        $records = $this->service('logger', RecordingLogger::class)->records;
        self::assertContains(['warning', 'Document extract: upload refused by the malware scan.', ['verdict' => 'error']], $records);
        self::assertStringNotContainsString('scanner-host', print_r($records, true));
    }

    #[Test]
    public function aLiteralEmptyDsnStillFailsTheBuild(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('scanner.clamd.dsn must start with unix:// or tcp://');

        $this->bootWith('', []);
    }

    /**
     * @param array<string, string> $env
     */
    private function bootWith(string $dsn, array $env): void
    {
        $this->boot(['scanner' => ['service' => null, 'clamd' => ['dsn' => $dsn, 'connect_timeout' => 1.0, 'read_timeout' => 5]]], ['recording_logger' => true], env: $env);
    }

    private function intake(): void
    {
        $this->service(IntakeService::class, IntakeService::class)->intake(new IntakeRequest(new TenantId('default'), new ActorId('alice'), 'receipt', $this->files->png()));
    }
}
