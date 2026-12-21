<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Engine;

use Nowo\DocumentExtractKitBundle\Application\IntakeRequest;
use Nowo\DocumentExtractKitBundle\Application\IntakeService;
use Nowo\DocumentExtractKitBundle\Bridge\Anthropic\AnthropicClientFactory;
use Nowo\DocumentExtractKitBundle\Bridge\Anthropic\AnthropicExtractor;
use Nowo\DocumentExtractKitBundle\Bridge\Anthropic\AnthropicTransport;
use Nowo\DocumentExtractKitBundle\Bridge\Http\RemoteAnswer;
use Nowo\DocumentExtractKitBundle\Bridge\Http\RemoteCall;
use Nowo\DocumentExtractKitBundle\Bridge\OpenAiCompatible\OpenAiCompatibleClient;
use Nowo\DocumentExtractKitBundle\Bridge\OpenAiCompatible\OpenAiCompatibleExtractor;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\ReceiptType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Nowo\DocumentExtractKitBundle\Tests\Integration\KernelTestCase;
use Nowo\DocumentExtractKitBundle\Tests\Support\Files;
use Nowo\DocumentExtractKitBundle\Tests\Support\ModelApi;
use Nowo\DocumentExtractKitBundle\Tests\Support\RoutedHttpClient;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function array_column;
use function array_replace_recursive;
use function microtime;
use function trim;

/**
 * Both remote engines as the bundle wires them, on the curl and native transports, against a local server: the time
 * limits, the daily cap when a call is cut, no redirect, the answer size and a base URL from the environment.
 */
#[CoversClass(RemoteCall::class)]
#[CoversClass(RemoteAnswer::class)]
#[CoversClass(AnthropicTransport::class)]
#[CoversClass(AnthropicClientFactory::class)]
#[CoversClass(AnthropicExtractor::class)]
#[CoversClass(OpenAiCompatibleClient::class)]
#[CoversClass(ConfigurationTree::class)]
#[CoversClass(ServiceDefinitions::class)]
final class RemoteCallLimitsTest extends KernelTestCase
{
    private const CLAUDE = AnthropicExtractor::NAME;

    private const LOCAL = OpenAiCompatibleExtractor::NAME;

    private Files $files;

    private RoutedHttpClient $http;

    /** @var list<ModelApi> */
    private array $servers = [];

    protected function setUp(): void
    {
        $this->files = new Files();
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop();
        }
        $this->files->cleanUp();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function engines(): iterable
    {
        foreach ([self::CLAUDE, self::LOCAL] as $engine) {
            foreach (['curl', 'native'] as $transport) {
                yield $engine . ' on ' . $transport => [$engine, $transport];
            }
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function cutCalls(): iterable
    {
        foreach (self::engines() as $name => [$engine, $transport]) {
            foreach (['silent', 'close', 'cut'] as $behaviour) {
                yield $name . ', ' . $behaviour => [$engine, $transport, $behaviour];
            }
        }
    }

    #[Test]
    #[DataProvider('cutCalls')]
    public function aCutCallKeepsItsPlaceInTheDailyCap(string $engine, string $transport, string $behaviour): void
    {
        $server = $this->server($behaviour);
        $this->start($engine, $transport, $server->url(), ['remote' => ['daily_calls' => 1]]);

        $first  = $this->upload('one');
        $second = $this->upload('two');

        self::assertCount(1, $server->requests(), 'the cap is one call');
        self::assertSame('engine_unavailable', $first->failure);
        self::assertSame('budget', $second->failure);
    }

    #[Test]
    #[DataProvider('engines')]
    public function aRefusedConnectionGivesItsPlaceBack(string $engine, string $transport): void
    {
        $gone = $this->server('answer');
        $this->start($engine, $transport, $gone->url(), ['remote' => ['daily_calls' => 1]]);
        $gone->stop();

        self::assertSame('engine_unavailable', $this->upload('one')->failure);

        $server             = $this->server('answer');
        $this->http->target = $server->url();
        self::assertSame(ExtractionStatus::PendingReview, $this->upload('two')->status);
        self::assertCount(1, $server->requests());
    }

    #[Test]
    #[DataProvider('engines')]
    public function aSilentGenerationLongerThanTheConnectTimeoutIsNotCut(string $engine, string $transport): void
    {
        $this->start($engine, $transport, $this->server('delay:2.5')->url(), ['engines' => [$engine => ['timeout' => 60] + ($engine === self::CLAUDE ? ['connect_timeout' => 1] : [])]]);

        self::assertSame('12.00', $this->extract($engine)->fields['total']);
    }

    /**
     * Bytes keep arriving, so only the total limit can end this call.
     */
    #[Test]
    #[DataProvider('engines')]
    public function theTotalTimeLimitEndsATrickledAnswer(string $engine, string $transport): void
    {
        $this->start($engine, $transport, $this->server('trickle')->url());

        $start = microtime(true);
        $this->assertFails($engine, 'timeout', true, true);
        $elapsed = microtime(true) - $start;

        self::assertGreaterThan(4.5, $elapsed);
        self::assertLessThan(40.0, $elapsed, 'the server trickles for 60 s');
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function redirects(): iterable
    {
        foreach (self::engines() as $name => [$engine, $transport]) {
            foreach ([301, 302, 303, 307, 308] as $status) {
                yield $name . ', ' . $status => [$engine, $transport, $status];
            }
        }
    }

    #[Test]
    #[DataProvider('redirects')]
    public function aRedirectSendsNothingToTheOtherHost(string $engine, string $transport, int $status): void
    {
        $other  = $this->server('answer');
        $server = $this->server('redirect:' . $status . ':' . $other->port);
        $this->start($engine, $transport, $server->url());

        $this->assertFails($engine, 'redirect', false, true);

        self::assertCount(1, $server->requests());
        self::assertSame([], $other->requests());
    }

    #[Test]
    #[DataProvider('engines')]
    public function anErrorStatusKeepsItsReason(string $engine, string $transport): void
    {
        $this->start($engine, $transport, $this->server('status:429,status:503,status:401')->url());

        $this->assertFails($engine, 'rate_limited', true, true);
        $this->assertFails($engine, 'provider_error', true, true);
        $this->assertFails($engine, 'rejected', false, true);
    }

    #[Test]
    #[DataProvider('engines')]
    public function anOversizedAnswerIsRefusedWhileItIsRead(string $engine, string $transport): void
    {
        $this->start($engine, $transport, $this->server('large:' . (AnthropicTransport::MAX_RESPONSE + 1048576))->url());

        $this->assertFails($engine, 'too_large', false, true);
    }

    #[Test]
    #[DataProvider('engines')]
    public function aBaseUrlFromTheEnvironmentIsUsed(string $engine, string $transport): void
    {
        $server   = $this->server('answer');
        $switches = $engine === self::LOCAL ? ['allow_private' => '%env(bool:DX_TEST_SWITCH)%', 'allow_http' => '%env(bool:DX_TEST_SWITCH)%'] : [];
        $this->start($engine, $transport, $server->url(), ['engines' => [$engine => ['base_url' => '%env(DX_TEST_BASE_URL)%'] + $switches]], ['DX_TEST_BASE_URL' => self::baseUrl($engine), 'DX_TEST_SWITCH' => '1']);
        self::assertSame('12.00', $this->extract($engine)->fields['total']);
        self::assertCount(1, $server->requests());

        $this->start($engine, $transport, $server->url(), ['engines' => [$engine => ['base_url' => 'https://%env(DX_TEST_HOST)%/v1']]], ['DX_TEST_HOST' => 'model.test.invalid']);
        self::assertTrue($this->engine($engine)->isAvailable(new TenantId('default')));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badBaseUrls(): iterable
    {
        foreach ([self::CLAUDE, self::LOCAL] as $engine) {
            foreach (['', 'model.test.invalid', 'ftp://model.test.invalid', 'https://user:pass@model.test.invalid', 'https://model.test.invalid/?a=b', 'https://model.test.invalid/#a', "https://model.test.invalid\n", 'https://model.test.invalid:99999999', 'https://model.test.invalid:65536', 'https://model.test.invalid:99999/v1'] as $url) {
                yield $engine . ' "' . trim($url) . '"' . ($url === trim($url) ? '' : ' with a line break') => [$engine, $url];
            }
        }
        yield 'the hosted API over plain http' => [self::CLAUDE, 'http://model.test.invalid'];
        yield 'the local model over plain http without the switches' => [self::LOCAL, 'http://127.0.0.1:9/v1'];
    }

    #[Test]
    #[DataProvider('badBaseUrls')]
    public function aBadBaseUrlFromTheEnvironmentSendsNothing(string $engine, string $url): void
    {
        $server   = $this->server('answer');
        $switches = $engine === self::LOCAL ? ['allow_http' => false, 'allow_private' => false] : [];
        $this->start($engine, 'curl', $server->url(), ['engines' => [$engine => ['base_url' => '%env(DX_TEST_BASE_URL)%'] + $switches]], ['DX_TEST_BASE_URL' => $url]);

        self::assertFalse($this->engine($engine)->isAvailable(new TenantId('default')));
        $this->assertFails($engine, 'unavailable', false, false);
        self::assertSame([], $server->requests());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function reuse(): iterable
    {
        yield 'curl, one connection per call' => ['curl', false];
        yield 'curl, a connection kept by the client' => ['curl', true];
        yield 'native' => ['native', false];
    }

    /**
     * A long worker calls many times with one client: on a kept connection the connect time may be 0.
     */
    #[Test]
    #[DataProvider('reuse')]
    public function aSecondCallThatIsCutCountsAlsoOnAKeptConnection(string $transport, bool $kept): void
    {
        $server = $this->server('answer,silent');
        $call   = new RemoteCall(new RoutedHttpClient(self::transport($transport), $server->url(), $kept ? [] : null), 2.0, 65536);
        self::assertTrue($call->send('POST', $server->url() . '/v1/messages', [], 'one')->successful());

        try {
            $call->send('POST', $server->url() . '/v1/messages', [], 'two');
            self::fail('The second call must be cut.');
        } catch (EngineFailedException $e) {
            self::assertSame(['timeout', true, true], [$e->reason, $e->transient, $e->reachedProvider]);
        }
        self::assertSame($kept ? [1, 1] : [1, 2], array_column($server->requests(), 'connection'));
    }

    /**
     * On a kept connection curl would send the request again when the server hangs up: two calls for one reservation.
     */
    #[Test]
    #[DataProvider('engines')]
    public function aDroppedSecondCallIsSentOnce(string $engine, string $transport): void
    {
        $server = $this->server('answer,close,answer');
        $this->start($engine, $transport, $server->url());

        $this->extract($engine);
        $this->assertFails($engine, 'connection', true, true);

        self::assertCount(2, $server->requests());
    }

    /**
     * Boots the bundle with one remote engine on a real transport to `$target`.
     *
     * @param array<string, mixed> $overrides
     * @param array<string, string> $env
     */
    private function start(string $engine, string $transport, string $target, array $overrides = [], array $env = []): void
    {
        $engines = [
            self::CLAUDE => ['enabled' => true, 'api_key' => 'test-key', 'base_url' => self::baseUrl($engine), 'timeout' => 5],
            self::LOCAL  => ['enabled' => true, 'model' => 'local-vision', 'base_url' => self::baseUrl($engine), 'allow_private' => true, 'allow_http' => true, 'timeout' => 5],
        ];
        /** @var array<string, mixed> $config */
        $config = array_replace_recursive([
            'remote'  => ['enabled' => true, 'tenants' => ['default'], 'daily_calls' => 10, 'daily_pages' => 100],
            'engines' => ['tesseract' => ['binary' => '/nonexistent/tesseract', 'pdftoppm' => '/nonexistent/pdftoppm'], $engine => $engines[$engine]],
        ], $overrides);
        $container  = $this->boot($config, ['fake_llm' => true], env: $env);
        $this->http = new RoutedHttpClient(self::transport($transport), $target);
        $container->set('test.llm_http', $this->http);
    }

    private static function baseUrl(string $engine): string
    {
        return $engine === self::CLAUDE ? 'https://model.test.invalid' : 'http://127.0.0.1:9/v1';
    }

    private static function transport(string $name): HttpClientInterface
    {
        return $name === 'curl' ? new CurlHttpClient() : new NativeHttpClient();
    }

    private function server(string $behaviours): ModelApi
    {
        return $this->servers[] = new ModelApi($behaviours);
    }

    private function engine(string $name): DocumentExtractorInterface
    {
        return $name === self::CLAUDE ? $this->service(AnthropicExtractor::class, AnthropicExtractor::class) : $this->service(OpenAiCompatibleExtractor::class, OpenAiCompatibleExtractor::class);
    }

    private function extract(string $engine): EngineCandidate
    {
        return $this->engine($engine)->extract(new ExtractionInput(SequentialIdGenerator::id(1), new TenantId('default'), new ActorId('alice'), 'image/png', $this->files->png(), 1), $this->service(ReceiptType::class, ReceiptType::class));
    }

    private function assertFails(string $engine, string $reason, bool $transient, bool $reached): void
    {
        try {
            $this->extract($engine);
        } catch (EngineFailedException $e) {
            self::assertSame([$reason, $transient, $reached], [$e->reason, $e->transient, $e->reachedProvider]);
            self::assertNull($e->getPrevious());

            return;
        }
        self::fail('The call must fail.');
    }

    private function upload(string $key): Extraction
    {
        $doc    = $this->service(IntakeService::class, IntakeService::class)->intake(new IntakeRequest(new TenantId('default'), new ActorId('alice'), 'receipt', $this->files->png(), idempotencyKey: $key));
        $stored = $this->service(ExtractionStoreInterface::class, ExtractionStoreInterface::class)->find($doc->id);
        self::assertNotNull($stored);

        return $stored;
    }
}
