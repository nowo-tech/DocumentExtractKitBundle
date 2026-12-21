<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Bridge\OpenAiCompatible;

use Closure;
use Nowo\DocumentExtractKitBundle\Bridge\OpenAiCompatible\OpenAiCompatibleClient;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeDnsLookup;
use Nowo\OutboundUrlGuardBundle\Guard\ConfiguredAllowPrivateResolver;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuardFactory;
use Nowo\OutboundUrlGuardBundle\Guard\RuntimeOutboundUrlGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Throwable;

use function array_filter;
use function array_shift;
use function array_values;
use function implode;
use function is_string;
use function json_decode;
use function json_encode;
use function str_repeat;

use const INF;
use const JSON_THROW_ON_ERROR;

/**
 * The guarded chat-completions call on a fake HTTP transport and a fake resolver: URL rules, SSRF refusals, the DNS
 * pin, no redirects, no proxy, size and time limits, static failure reasons and the key kept out of errors.
 */
#[CoversClass(OpenAiCompatibleClient::class)]
final class OpenAiCompatibleClientTest extends TestCase
{
    private const KEY = 'local-test-key-not-a-secret';

    /** @var list<array{method: string, url: string, headers: list<string>, body: string, options: array<mixed>}> */
    private array $requests = [];

    private FakeDnsLookup $dns;

    protected function setUp(): void
    {
        $this->dns = new FakeDnsLookup(['models.example.net' => ['93.184.215.14', '2606:2800:21f:cb07:6820:80da:af6b:8b2c'], 'lan-model.example.net' => ['192.168.1.20'], 'mapped-model.example.net' => ['::ffff:8.8.8.8'], 'metadata.example.net' => ['169.254.169.254']]);
    }

    /**
     * @return iterable<string, array{string|null, bool, bool, string|null}>
     */
    public static function endpoints(): iterable
    {
        yield 'https' => ['https://models.example.net/v1/', false, false, 'https://models.example.net/v1/chat/completions'];
        yield 'missing' => [null, false, false, null];
        yield 'padded' => [' https://models.example.net/v1', false, false, null];
        yield 'blank' => ['  ', false, false, null];
        yield 'not a URL' => ['models', false, false, null];
        yield 'user info' => ['https://user:pass@models.example.net/v1', false, false, null];
        yield 'query' => ['https://models.example.net/v1?x=1', false, false, null];
        yield 'fragment' => ['https://models.example.net/v1#x', false, false, null];
        yield 'ftp' => ['ftp://models.example.net/v1', true, true, null];
        yield 'http without switches' => ['http://192.168.1.20:8080/v1', false, false, null];
        yield 'http with allow_http only' => ['http://192.168.1.20:8080/v1', false, true, null];
        yield 'http with allow_private only' => ['http://192.168.1.20:8080/v1', true, false, null];
        yield 'http with both' => ['http://192.168.1.20:8080/v1', true, true, 'http://192.168.1.20:8080/v1/chat/completions'];
    }

    #[DataProvider('endpoints')]
    public function testEndpointForm(?string $base, bool $allowPrivate, bool $allowHttp, ?string $expected): void
    {
        self::assertSame($expected, $this->client($base, [], $allowPrivate, $allowHttp)->endpoint());
    }

    public function testSendsOneGuardedRequestPinnedToTheCheckedAddress(): void
    {
        $client = $this->client('https://models.example.net/v1', [self::answer()]);

        $envelope = $client->complete(['model' => 'local-vision', 'messages' => []], self::KEY);

        self::assertSame(['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => '{}']]]], $envelope);
        self::assertCount(1, $this->requests);
        $request = $this->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://models.example.net/v1/chat/completions', $request['url']);
        self::assertSame(['models.example.net' => '93.184.215.14', 'models.example.net.' => '93.184.215.14'], $request['options']['resolve'], 'the address the guard checked is pinned (both spellings)');
        self::assertSame(0, $request['options']['max_redirects']);
        self::assertSame('*', $request['options']['no_proxy'], 'an environment proxy would bypass the pin');
        self::assertSame(180.0, $request['options']['timeout']);
        self::assertSame(180.0, $request['options']['max_duration']);
        self::assertContains('Authorization: Bearer ' . self::KEY, $request['headers']);
        self::assertSame(['model' => 'local-vision', 'messages' => []], json_decode($request['body'], true, 8, JSON_THROW_ON_ERROR));
        self::assertSame(['models.example.net', 'models.example.net'], $this->dns->lookups, 'one A and one AAAA lookup, no second resolution');
    }

    public function testEveryCallIsCheckedAgainSoARebindingAnswerIsRefused(): void
    {
        $client = $this->client('https://models.example.net/v1', [self::answer(), self::answer()]);
        $client->complete([], null);
        self::assertStringNotContainsString('Authorization', implode("\n", $this->requests[0]['headers']), 'no key, no header');

        $this->dns->answers['models.example.net'] = ['10.0.0.5'];
        $this->assertFails(static fn (): array => $client->complete([], self::KEY), 'unsafe_url', false, false);
        self::assertCount(1, $this->requests, 'nothing sent to the rebound address');
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function refusedTargets(): iterable
    {
        yield 'private name' => ['https://lan-model.example.net/v1', false];
        yield 'loopback literal' => ['https://127.0.0.1:8443/v1', false];
        yield 'localhost' => ['https://localhost/v1', false];
        yield 'metadata literal' => ['https://169.254.169.254/v1', true];
        yield 'metadata by DNS' => ['https://metadata.example.net/v1', true];
        yield 'unresolvable' => ['https://unknown.example.net/v1', false];
    }

    #[DataProvider('refusedTargets')]
    public function testRefusesPrivateAndMetadataTargets(string $base, bool $allowPrivate): void
    {
        $this->assertFails(fn (): array => $this->client($base, [self::answer()], $allowPrivate)->complete([], self::KEY), 'unsafe_url', false, false);
        self::assertSame([], $this->requests);
    }

    public function testAllowPrivateReachesALanServerPinned(): void
    {
        $this->client('https://lan-model.example.net/v1', [self::answer()], true)->complete([], null);
        self::assertSame(['lan-model.example.net' => '192.168.1.20', 'lan-model.example.net.' => '192.168.1.20'], $this->requests[0]['options']['resolve']);

        $this->requests = [];
        $this->client('http://192.168.1.20:8080/v1', [self::answer()], true, true)->complete([], null);
        self::assertSame('http://192.168.1.20:8080/v1/chat/completions', $this->requests[0]['url']);
        self::assertSame([], $this->requests[0]['options']['resolve'], 'a literal address needs no pin');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function publicCleartextTargets(): iterable
    {
        yield 'public name' => ['http://models.example.net/v1'];
        yield 'public literal' => ['http://93.184.215.14:8080/v1'];
        yield 'public IPv6 literal' => ['http://[2606:2800:21f:cb07:6820:80da:af6b:8b2c]:8080/v1'];
        // ZNT-v-L1: IPv4-mapped, NAT64 and 6to4 forms of a public IPv4 are that public IPv4.
        yield 'mapped public IPv4, dotted' => ['http://[::ffff:8.8.8.8]:8080/v1'];
        yield 'mapped public IPv4, hex' => ['http://[::ffff:808:808]:8080/v1'];
        yield 'NAT64 public IPv4' => ['http://[64:ff9b::808:808]:8080/v1'];
        yield '6to4 public IPv4' => ['http://[2002:808:808::1]:8080/v1'];
        yield 'name pinned to a mapped public AAAA' => ['http://mapped-model.example.net/v1'];
    }

    public function testPlainHttpNeverReachesAMetadataAddressEvenIfTheGuardLetItThrough(): void
    {
        $method = new ReflectionMethod(OpenAiCompatibleClient::class, 'cleartextAllowed');
        self::assertFalse($method->invoke(null, 'http://metadata.example.net/v1', ['metadata.example.net' => '169.254.169.254']));
        self::assertFalse($method->invoke(null, 'http://[fe80::1]/v1', []));
        self::assertFalse($method->invoke(null, 'http://[::ffff:169.254.169.254]/v1', []));
        self::assertFalse($method->invoke(null, 'http://model.example.net/v1', ['model.example.net' => 'not-an-ip']));
        self::assertTrue($method->invoke(null, 'http://[::ffff:192.168.1.20]/v1', []), 'a mapped private address is private');
        self::assertTrue($method->invoke(null, 'https://[::ffff:8.8.8.8]/v1', []), 'https is never limited');
    }

    /**
     * ZNT-L2: `allow_private` allows a private answer, it does not require one; plain http to a public address is
     * refused even with both switches on, before anything (page images, the key) is sent.
     */
    #[DataProvider('publicCleartextTargets')]
    public function testPlainHttpToAPublicAddressIsRefusedEvenWithBothSwitches(string $base): void
    {
        $this->assertFails(fn (): array => $this->client($base, [self::answer()], true, true)->complete([], self::KEY), 'unsafe_url', false, false);
        self::assertSame([], $this->requests);
    }

    public function testPlainHttpReachesPrivateAndLoopbackAddresses(): void
    {
        $this->client('http://lan-model.example.net:8080/v1', [self::answer()], true, true)->complete([], null);
        self::assertSame('http://lan-model.example.net:8080/v1/chat/completions', $this->requests[0]['url'], 'a name pinned to a private address');
        $this->client('http://127.0.0.1:11434/v1', [self::answer()], true, true)->complete([], null);
        $this->client('http://[::1]:11434/v1', [self::answer()], true, true)->complete([], null);
        self::assertCount(3, $this->requests);
    }

    public function testWithoutABaseUrlNothingIsSent(): void
    {
        $this->assertFails(fn (): array => $this->client(null, [])->complete([], null), 'unavailable', false, false);
    }

    public function testABodyThatCannotBeWrittenAsJsonIsRefused(): void
    {
        $this->assertFails(fn (): array => $this->client('https://models.example.net/v1', [])->complete(['x' => INF], null), 'invalid_request', false, false);
        self::assertSame([], $this->requests);
    }

    /**
     * @return iterable<string, array{int, string, bool}>
     */
    public static function statuses(): iterable
    {
        yield 'redirect' => [302, 'redirect', false];
        yield 'not modified' => [304, 'redirect', false];
        yield 'unauthorised' => [401, 'rejected', false];
        yield 'bad request' => [400, 'rejected', false];
        yield 'request timeout' => [408, 'timeout', true];
        yield 'rate limited' => [429, 'rate_limited', true];
        yield 'server error' => [500, 'provider_error', true];
        yield 'unavailable' => [503, 'provider_error', true];
    }

    #[DataProvider('statuses')]
    public function testNon2xxAnswersFailWithAStaticReason(int $status, string $reason, bool $transient): void
    {
        $response = new MockResponse('{"error": {"message": "echo ' . self::KEY . '"}}', ['http_code' => $status, 'response_headers' => ['Location' => 'http://169.254.169.254/']]);
        $e        = $this->assertFails(fn (): array => $this->client('https://models.example.net/v1', [$response])->complete([], self::KEY), $reason, $transient, true);
        self::assertStringNotContainsString(self::KEY, $e->getMessage());
        self::assertCount(1, $this->requests, 'a redirect is never followed');
    }

    public function testADeclaredOrStreamedAnswerAboveTheCapIsCut(): void
    {
        $declared = new MockResponse(str_repeat(' ', 70000), ['response_headers' => ['Content-Length' => '70000']]);
        $this->assertFails(fn (): array => $this->client('https://models.example.net/v1', [$declared], maxBytes: 65536)->complete([], null), 'too_large', false, true);

        $streamed = new MockResponse((static function (): iterable {
            yield str_repeat(' ', 40000);
            yield str_repeat(' ', 40000);
        })());
        $this->assertFails(fn (): array => $this->client('https://models.example.net/v1', [$streamed], maxBytes: 65536)->complete([], null), 'too_large', false, true);

        $fits = new MockResponse(json_encode(['ok' => str_repeat('a', 1000)], JSON_THROW_ON_ERROR), ['response_headers' => ['Content-Length' => 'unknown']]);
        self::assertSame(['ok' => str_repeat('a', 1000)], $this->client('https://models.example.net/v1', [$fits], maxBytes: 65536)->complete([], null));
    }

    public function testTransportFailuresKeepNoProviderMessage(): void
    {
        // The transport does not say whether it connected (no connect_time): the call counts.
        $timeout = $this->assertFails(fn (): array => $this->client('https://models.example.net/v1', [new MockResponse([''])])->complete([], self::KEY), 'timeout', true, true);
        self::assertNull($timeout->getPrevious());

        $this->assertFails(fn (): array => $this->client('https://models.example.net/v1', [new MockResponse('', ['error' => 'reset'])])->complete([], self::KEY), 'connection', true, true);

        $broken = $this->assertFails(fn (): array => $this->client('https://models.example.net/v1', [new MockResponse('', ['error' => 'connection refused by ' . self::KEY, 'connect_time' => 0.0])])->complete([], self::KEY), 'connection', true, false);
        self::assertNull($broken->getPrevious());
        self::assertStringNotContainsString(self::KEY, $broken->getMessage());

        // Thrown before there is a response, as for a name that does not resolve.
        $this->assertFails(fn (): array => $this->client('https://models.example.net/v1', [new TransportException('unresolved')])->complete([], self::KEY), 'connection', true, false);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badEnvelopes(): iterable
    {
        yield 'not JSON' => ['<html>proxy error</html>'];
        yield 'too deep' => [str_repeat('[', 20) . str_repeat(']', 20)];
        yield 'scalar' => ['"text"'];
    }

    #[DataProvider('badEnvelopes')]
    public function testAnEnvelopeThatIsNotAJsonObjectIsInvalid(string $body): void
    {
        $this->assertFails(fn (): array => $this->client('https://models.example.net/v1', [new MockResponse($body)])->complete([], null), 'invalid_output', false, true);
    }

    /**
     * A client on the fake transport with its own guard.
     *
     * @param list<MockResponse|Throwable> $answers
     */
    private function client(?string $base, array $answers, bool $allowPrivate = false, bool $allowHttp = false, int $maxBytes = 4194304): OpenAiCompatibleClient
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            self::assertIsArray($options['headers']);
            self::assertIsString($options['body']);
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => array_values(array_filter($options['headers'], is_string(...))), 'body' => $options['body'], 'options' => $options];
            $answer           = array_shift($answers) ?? new MockResponse('{}');
            if ($answer instanceof Throwable) {
                throw $answer;
            }

            return $answer;
        });
        $guard = new RuntimeOutboundUrlGuard(new OutboundUrlGuardFactory(new ConfiguredAllowPrivateResolver($allowPrivate), true, $this->dns));

        return new OpenAiCompatibleClient($http, $guard, $base, $allowPrivate, $allowHttp, 180.0, $maxBytes);
    }

    /**
     * A chat-completions answer.
     */
    private static function answer(): MockResponse
    {
        return new MockResponse(json_encode(['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => '{}']]]], JSON_THROW_ON_ERROR), ['response_headers' => ['Content-Type' => 'application/json']]);
    }

    /**
     * @param Closure(): mixed $call
     */
    private function assertFails(Closure $call, string $reason, bool $transient, bool $reached): EngineFailedException
    {
        try {
            $call();
        } catch (EngineFailedException $e) {
            self::assertSame($reason, $e->reason);
            self::assertSame($transient, $e->transient, 'transient');
            self::assertSame($reached, $e->reachedProvider, 'reached provider');

            return $e;
        }
        self::fail('No failure.');
    }
}
