<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Bridge\Anthropic;

use Anthropic\Client;
use Anthropic\RequestOptions;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Psr\Http\Client\ClientInterface;
use SensitiveParameter;

use function parse_url;
use function preg_match;

/**
 * Builds the official SDK client for one call: the API key and base URL are always passed explicitly (the SDK then
 * reads neither `ANTHROPIC_API_KEY` nor `ANTHROPIC_BASE_URL`), OpenTelemetry is off (no document content in spans),
 * and the HTTP transport is the bundle's timed PSR-18 client. The SDK still adds the headers of an
 * `ANTHROPIC_CUSTOM_HEADERS` environment variable when one is set. A client is built per call, so a rotated key is
 * used at once and nothing outlives the request.
 */
final readonly class AnthropicClientFactory
{
    /** The base URL rule: https, host, optional port and path. Checked at build time for a literal, on every call always. */
    public const BASE_URL = '#\Ahttps://[a-z0-9.-]+(:\d{1,5})?(/[A-Za-z0-9._/-]*)?\z#D';

    /**
     * @param ClientInterface $transport PSR-18 client with the limits of a call ({@see AnthropicTransport})
     * @param string $baseUrl API base URL (env-only, https)
     *
     * The limits live on `$transport`: the SDK refuses its own `timeout` option with a transport it did not discover.
     * SDK retries are off (`maxRetries: 0`): one budget reservation is one provider call; a transient failure is
     * retried by the pipeline (a new attempt, a new reservation).
     */
    public function __construct(
        private ClientInterface $transport,
        private string $baseUrl = 'https://api.anthropic.com',
    ) {
    }

    /**
     * Whether a base URL follows {@see self::BASE_URL}, with a port up to 65535 (`parse_url()` refuses a higher one).
     */
    public static function allows(string $baseUrl): bool
    {
        return preg_match(self::BASE_URL, $baseUrl) === 1 && parse_url($baseUrl) !== false;
    }

    /**
     * Whether the base URL, as resolved at run time, is allowed ({@see self::allows()}).
     */
    public function usable(): bool
    {
        return self::allows($this->baseUrl);
    }

    /**
     * A client using `$apiKey`.
     *
     * @throws EngineFailedException when the base URL is not allowed (nothing is sent)
     */
    public function create(#[SensitiveParameter] string $apiKey): Client
    {
        if (!$this->usable()) {
            throw new EngineFailedException('unavailable', false, null, false);
        }

        return new Client(
            apiKey: $apiKey,
            baseUrl: $this->baseUrl,
            requestOptions: RequestOptions::with(maxRetries: 0, transporter: $this->transport),
            openTelemetry: false,
        );
    }
}
