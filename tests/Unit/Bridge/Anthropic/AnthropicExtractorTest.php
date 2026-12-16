<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Bridge\Anthropic;

use Anthropic\Core\Exceptions\APITimeoutException;
use Anthropic\Core\Exceptions\RetryableException;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Bridge\Anthropic\AnthropicClientFactory;
use Nowo\DocumentExtractKitBundle\Bridge\Anthropic\AnthropicExtractor;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeConfigProvider;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeDocumentType;
use Nowo\DocumentExtractKitBundle\Tests\Support\Files;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingHttpClient;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

use function base64_encode;
use function file_get_contents;
use function str_repeat;

/**
 * The Claude engine through the official SDK on a recorded PSR-18 transport: request shape, structured output, stop
 * reasons, provider errors, keys and models per tenant.
 */
#[CoversClass(AnthropicExtractor::class)]
#[CoversClass(AnthropicClientFactory::class)]
final class AnthropicExtractorTest extends TestCase
{
    private RecordingHttpClient $http;

    private FakeConfigProvider $config;

    private Files $files;

    private FakeDocumentType $type;

    private string $key;

    protected function setUp(): void
    {
        $this->http   = new RecordingHttpClient();
        $this->key    = 'sk-ant-REDACTED-TEST';
        $this->config = new FakeConfigProvider(anthropicApiKey: $this->key);
        $this->files  = new Files();
        $this->type   = new FakeDocumentType();
    }

    protected function tearDown(): void
    {
        $this->files->cleanUp();
    }

    public function testDescribesItself(): void
    {
        $engine = new AnthropicExtractor(new AnthropicClientFactory($this->http), new Settings($this->config), 1000, 'eu', 'zero-retention');
        $tenant = new TenantId('acme');

        self::assertSame(AnthropicExtractor::NAME, $engine->name());
        self::assertSame(EngineKind::Remote, $engine->kind());
        self::assertSame('eu', $engine->region($tenant));
        self::assertSame('zero-retention', $engine->retention($tenant));
        self::assertFalse($engine->meteredByHost());
        self::assertSame('claude-haiku-5-5', $engine->model($tenant));
        self::assertTrue($engine->isAvailable($tenant));
        $this->config->apiKeys['beta'] = null;
        self::assertFalse($engine->isAvailable(new TenantId('beta')));

        $estimate = $engine->estimate($this->input('application/pdf', pages: 3), $this->type);
        self::assertSame([3, 9000, 1000], [$estimate->pages, $estimate->inputTokens, $estimate->outputTokens]);
    }

    public function testSupportsPdfsAndTheApisImageTypes(): void
    {
        $engine = $this->engine();

        foreach (['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp'] as $mediaType) {
            self::assertTrue($engine->supports($this->input($mediaType), $this->type), $mediaType);
        }
        foreach (['image/tiff', 'text/csv', 'application/xml'] as $mediaType) {
            self::assertFalse($engine->supports($this->input($mediaType), $this->type), $mediaType);
        }
    }

    public function testSendsAPdfWithTheSchemaAndReadsTheStructuredAnswer(): void
    {
        $this->http->answers[] = RecordingHttpClient::json(200, self::message('{"total":"12.00","number":"F-1"}', 'end_turn', 'claude-haiku-5-5-20261001'));
        $input                 = $this->input('application/pdf', pages: 2);

        $candidate = $this->engine()->extract($input, $this->type);

        self::assertSame(['total' => '12.00', 'number' => 'F-1'], $candidate->fields);
        self::assertSame([], $candidate->fieldConfidence);
        self::assertSame(0.8, $candidate->defaultConfidence);
        self::assertSame('claude-haiku-5-5-20261001', $candidate->model);
        self::assertSame([2, 1200, 34, null], [$candidate->usage->pages, $candidate->usage->inputTokens, $candidate->usage->outputTokens, $candidate->usage->estimatedCostMicros]);
        self::assertNull($candidate->text);

        self::assertCount(1, $this->http->requests);
        $request = $this->http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.test.invalid/v1/messages', (string) $request->getUri());
        self::assertStringContainsString($this->key, $request->getHeaderLine('X-Api-Key') . $request->getHeaderLine('Authorization'));
        $body = $this->http->body();
        self::assertSame(Settings::DEFAULT_MODEL, $body['model']);
        self::assertSame(16000, $body['max_tokens']);
        self::assertSame(AnthropicExtractor::SYSTEM, $body['system']);
        self::assertSame(['format' => ['type' => 'json_schema', 'schema' => $this->type->jsonSchema()]], $body['output_config']);
        self::assertEquals([[
            'role'    => 'user',
            'content' => [
                ['type' => 'document', 'source' => ['type' => 'base64', 'data' => base64_encode((string) file_get_contents($input->path)), 'media_type' => 'application/pdf']],
                ['type' => 'text', 'text' => $this->type->instructions()],
            ],
        ]], self::messages($body['messages']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function images(): iterable
    {
        yield 'jpeg' => ['image/jpeg'];
        yield 'png' => ['image/png'];
        yield 'gif' => ['image/gif'];
        yield 'webp' => ['image/webp'];
    }

    #[DataProvider('images')]
    public function testSendsAnImageWithItsMediaType(string $mediaType): void
    {
        $this->http->answers[] = RecordingHttpClient::json(200, self::message('{"total":"1"}'));

        $this->engine()->extract($this->input($mediaType), $this->type);

        $messages = self::messages($this->http->body()['messages']);
        self::assertSame('image', $messages[0]['content'][0]['type']);
        self::assertEquals(['type' => 'base64', 'data' => base64_encode('IMG'), 'media_type' => $mediaType], $messages[0]['content'][0]['source']);
    }

    public function testRefusesAnImageTypeTheApiDoesNotTakeWithoutCallingIt(): void
    {
        $e = $this->failure($this->input('image/tiff'));

        self::assertSame(['unsupported', false, false], [$e->reason, $e->transient, $e->reachedProvider]);
        self::assertSame([], $this->http->requests);
    }

    public function testUsesTheTenantsKeyAndModel(): void
    {
        $tenantKey                     = 'sk-ant-REDACTED-BETA';
        $this->config->apiKeys['beta'] = $tenantKey;
        $this->config->models['beta']  = 'claude-opus-5-5';
        $this->http->answers[]         = RecordingHttpClient::json(200, self::message('{"total":"1"}'));

        $this->engine()->extract($this->input('application/pdf', tenant: 'beta'), $this->type);

        $request = $this->http->requests[0];
        self::assertStringContainsString($tenantKey, $request->getHeaderLine('X-Api-Key') . $request->getHeaderLine('Authorization'));
        self::assertStringNotContainsString($this->key, $request->getHeaderLine('X-Api-Key') . $request->getHeaderLine('Authorization'));
        self::assertSame('claude-opus-5-5', $this->http->body()['model']);
    }

    public function testWithoutAKeyNothingIsSent(): void
    {
        $this->config->anthropicApiKey = null;

        $e = $this->failure($this->input('application/pdf'));

        self::assertSame(['unavailable', false, false], [$e->reason, $e->transient, $e->reachedProvider]);
        self::assertSame([], $this->http->requests);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function stops(): iterable
    {
        yield 'refusal' => ['refusal', 'refused'];
        yield 'max tokens' => ['max_tokens', 'truncated'];
        yield 'context window' => ['model_context_window_exceeded', 'truncated'];
        yield 'stop sequence' => ['stop_sequence', 'unexpected_stop'];
        yield 'tool use' => ['tool_use', 'unexpected_stop'];
    }

    #[DataProvider('stops')]
    public function testAnyStopOtherThanEndTurnFailsWithTheUsage(string $stopReason, string $reason): void
    {
        $this->http->answers[] = RecordingHttpClient::json(200, self::message('{"total":"1"}', $stopReason));

        $e = $this->failure($this->input('application/pdf', pages: 2));

        self::assertSame([$reason, false, true], [$e->reason, $e->transient, $e->reachedProvider]);
        self::assertNotNull($e->usage);
        self::assertSame([2, 1200, 34], [$e->usage->pages, $e->usage->inputTokens, $e->usage->outputTokens]);
        self::assertNull($e->getPrevious());
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     */
    public static function invalidAnswers(): iterable
    {
        yield 'no content' => [[]];
        yield 'no text' => [[['type' => 'thinking', 'thinking' => 'hm', 'signature' => 'sig']]];
        yield 'not json' => [[['type' => 'text', 'text' => 'Sure! {total: 12}', 'citations' => null]]];
        yield 'json scalar' => [[['type' => 'text', 'text' => '12', 'citations' => null]]];
        yield 'too deep' => [[['type' => 'text', 'text' => str_repeat('[', 40) . str_repeat(']', 40), 'citations' => null]]];
        yield 'too long' => [[['type' => 'text', 'text' => '"' . str_repeat('a', AnthropicExtractor::MAX_ANSWER) . '"', 'citations' => null]]];
    }

    /**
     * @param list<array<string, mixed>> $content
     */
    #[DataProvider('invalidAnswers')]
    public function testAnAnswerThatIsNotAJsonObjectIsInvalid(array $content): void
    {
        $this->http->answers[] = RecordingHttpClient::json(200, ['content' => $content] + self::message(''));

        $e = $this->failure($this->input('application/pdf'));

        self::assertSame(['invalid_output', false, true], [$e->reason, $e->transient, $e->reachedProvider]);
        self::assertSame(1200, $e->usage?->inputTokens);
    }

    public function testReadsTheFirstTextBlock(): void
    {
        $this->http->answers[] = RecordingHttpClient::json(200, ['content' => [
            ['type' => 'thinking', 'thinking' => 'hm', 'signature' => 'sig'],
            ['type' => 'text', 'text' => '{"total":"7"}', 'citations' => null],
            ['type' => 'text', 'text' => '{"total":"8"}', 'citations' => null],
        ]] + self::message(''));

        self::assertSame(['total' => '7'], $this->engine()->extract($this->input('application/pdf'), $this->type)->fields);
    }

    public function testAConnectionErrorNeverReachedTheProvider(): void
    {
        $this->http->answers[] = static fn (RequestInterface $request): NetworkExceptionInterface => new class('refused', $request) extends RuntimeException implements NetworkExceptionInterface {
            public function __construct(string $message, private readonly RequestInterface $request)
            {
                parent::__construct($message);
            }

            public function getRequest(): RequestInterface
            {
                return $this->request;
            }
        };

        $e = $this->failure($this->input('application/pdf'));

        self::assertSame(['connection', true, false], [$e->reason, $e->transient, $e->reachedProvider]);
        self::assertNull($e->usage);
        self::assertNull($e->getPrevious(), 'the provider exception is never chained');
    }

    public function testATimeoutMayHaveReachedTheProvider(): void
    {
        $this->http->answers[] = static fn (RequestInterface $request): APITimeoutException => new APITimeoutException($request);

        $e = $this->failure($this->input('application/pdf'));

        self::assertSame(['connection', true, true], [$e->reason, $e->transient, $e->reachedProvider]);
    }

    public function testARetryableSdkErrorIsTransient(): void
    {
        $this->http->answers[] = new RetryableException();

        $e = $this->failure($this->input('application/pdf'));

        self::assertSame(['rejected', true, true], [$e->reason, $e->transient, $e->reachedProvider]);
    }

    /**
     * @return iterable<string, array{int, string, string, bool}>
     */
    public static function statuses(): iterable
    {
        yield 'bad request' => [400, 'invalid_request_error', 'rejected', false];
        yield 'unauthorised' => [401, 'authentication_error', 'rejected', false];
        yield 'forbidden' => [403, 'permission_error', 'rejected', false];
        yield 'request timeout' => [408, 'timeout_error', 'timeout', true];
        yield 'too large' => [413, 'request_too_large', 'rejected', false];
        yield 'rate limited' => [429, 'rate_limit_error', 'rate_limited', true];
        yield 'server error' => [500, 'api_error', 'provider_error', true];
        yield 'unavailable' => [503, 'api_error', 'provider_error', true];
        yield 'overloaded' => [529, 'overloaded_error', 'provider_error', true];
    }

    #[DataProvider('statuses')]
    public function testApiErrorStatuses(int $status, string $type, string $reason, bool $transient): void
    {
        $this->http->answers[] = RecordingHttpClient::json($status, ['type' => 'error', 'error' => ['type' => $type, 'message' => 'Echo of request details']]);

        $e = $this->failure($this->input('application/pdf'));

        self::assertSame([$reason, $transient, true], [$e->reason, $e->transient, $e->reachedProvider]);
        self::assertNull($e->getPrevious());
        self::assertStringNotContainsString('Echo', $e->getMessage());
        self::assertCount(1, $this->http->requests, 'no SDK retry with max_retries 0');
    }

    public function testTheFactoryHonoursTheRetryBudget(): void
    {
        $this->http->answers[] = RecordingHttpClient::json(500, ['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'x']], ['retry-after-ms' => '1']);
        $this->http->answers[] = RecordingHttpClient::json(200, self::message('{"total":"1"}'));
        $engine                = new AnthropicExtractor(new AnthropicClientFactory($this->http, 'https://api.test.invalid', 1), new Settings($this->config));

        self::assertSame(['total' => '1'], $engine->extract($this->input('application/pdf'), $this->type)->fields);
        self::assertCount(2, $this->http->requests);
    }

    private function failure(ExtractionInput $input): EngineFailedException
    {
        try {
            $this->engine()->extract($input, $this->type);
        } catch (EngineFailedException $e) {
            return $e;
        }
        self::fail('Expected an engine failure.');
    }

    private function engine(): AnthropicExtractor
    {
        return new AnthropicExtractor(new AnthropicClientFactory($this->http, 'https://api.test.invalid', 0), new Settings($this->config));
    }

    private function input(string $mediaType, int $pages = 1, string $tenant = 'acme'): ExtractionInput
    {
        $path = $mediaType === 'application/pdf' ? $this->files->pdf($pages) : $this->files->write('IMG');

        return new ExtractionInput(SequentialIdGenerator::id(1), new TenantId($tenant), new ActorId('alice'), $mediaType, $path, $pages);
    }

    /**
     * A recorded Messages API answer.
     *
     * @return array<string, mixed>
     */
    private static function message(string $text, string $stopReason = 'end_turn', string $model = 'claude-haiku-5-5'): array
    {
        return [
            'id'            => 'msg_test',
            'type'          => 'message',
            'role'          => 'assistant',
            'model'         => $model,
            'content'       => [['type' => 'text', 'text' => $text, 'citations' => null]],
            'stop_reason'   => $stopReason,
            'stop_sequence' => null,
            'stop_details'  => null,
            'container'     => null,
            'diagnostics'   => null,
            'usage'         => [
                'input_tokens'                => 1200,
                'output_tokens'               => 34,
                'cache_creation_input_tokens' => 0,
                'cache_read_input_tokens'     => 0,
                'cache_creation'              => null,
                'inference_geo'               => null,
                'output_tokens_details'       => null,
                'server_tool_use'             => null,
                'service_tier'                => 'standard',
                'speed'                       => null,
            ],
        ];
    }

    /**
     * The messages of a request body.
     *
     * @return list<array{role: string, content: list<array<string, mixed>>}>
     */
    private static function messages(mixed $messages): array
    {
        self::assertIsArray($messages);
        /** @var list<array{role: string, content: list<array<string, mixed>>}> $typed */
        $typed = $messages;

        return $typed;
    }
}
