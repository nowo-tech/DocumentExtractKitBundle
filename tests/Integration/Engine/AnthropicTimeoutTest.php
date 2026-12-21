<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Engine;

use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Bridge\Anthropic\AnthropicClientFactory;
use Nowo\DocumentExtractKitBundle\Bridge\Anthropic\AnthropicExtractor;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Nowo\DocumentExtractKitBundle\Tests\Integration\KernelTestCase;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeConfigProvider;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeDocumentType;
use Nowo\DocumentExtractKitBundle\Tests\Support\Files;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Client\ClientInterface;
use ReflectionProperty;
use Symfony\Component\Process\Process;

use function dirname;
use function microtime;
use function trim;

use const PHP_BINARY;

/**
 * The Claude engine as the bundle wires it (its real HTTP client) against a local API that sends no byte while it
 * generates: the silence may last longer than `connect_timeout`, and `timeout` still bounds the whole call.
 */
#[CoversClass(ServiceDefinitions::class)]
final class AnthropicTimeoutTest extends KernelTestCase
{
    private Files $files;

    private ?Process $server = null;

    protected function setUp(): void
    {
        $this->files = new Files();
    }

    protected function tearDown(): void
    {
        $this->server?->stop(0);
        $this->files->cleanUp();
        parent::tearDown();
    }

    #[Test]
    public function aSilentGenerationLongerThanTheConnectTimeoutIsNotCut(): void
    {
        self::assertSame(['total' => '12.00'], $this->extract(silence: 2.5, timeout: 20)->fields);
    }

    #[Test]
    public function theTotalTimeoutStillBoundsASilentCall(): void
    {
        $start = microtime(true);
        try {
            $this->extract(silence: 12.0, timeout: 5);
            self::fail('The call must be cut at its total timeout.');
        } catch (EngineFailedException $e) {
            self::assertTrue($e->transient);
        }
        $elapsed = microtime(true) - $start;

        self::assertGreaterThan(4.5, $elapsed);
        self::assertLessThan(10.0, $elapsed);
    }

    /**
     * One call of the wired engine with `connect_timeout: 1` to an API silent for `$silence` seconds.
     */
    private function extract(float $silence, int $timeout): EngineCandidate
    {
        $this->server = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/bin/slow-model-api.php', (string) $silence], null, null, null, 60.0);
        $this->server->start();
        $port = '';
        $this->server->waitUntil(static function (string $type, string $buffer) use (&$port): bool {
            $port = trim($buffer);

            return $type === Process::OUT;
        });
        $this->boot(['engines' => ['anthropic' => ['enabled' => true, 'connect_timeout' => 1, 'timeout' => $timeout]]], schema: false);
        // The wired HTTP client, pointed at the local API (the configuration accepts https only).
        $transport = (new ReflectionProperty(AnthropicClientFactory::class, 'transport'))->getValue($this->service(AnthropicClientFactory::class, AnthropicClientFactory::class));
        self::assertInstanceOf(ClientInterface::class, $transport);
        $engine = new AnthropicExtractor(new AnthropicClientFactory($transport, 'http://127.0.0.1:' . $port), new Settings(new FakeConfigProvider(anthropicApiKey: 'test-key')), 1024);

        return $engine->extract(new ExtractionInput(SequentialIdGenerator::id(1), new TenantId('acme'), new ActorId('alice'), 'application/pdf', $this->files->pdf(1), 1), new FakeDocumentType());
    }
}
