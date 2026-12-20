<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Bridge\OpenAiCompatible;

use JsonException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\OutboundUrlGuardBundle\Exception\UnsafeOutboundUrlException;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuardInterface;
use Nowo\OutboundUrlGuardBundle\Network\PrivateNetworkTarget;
use SensitiveParameter;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function filter_var;
use function is_array;
use function is_numeric;
use function json_decode;
use function json_encode;
use function parse_url;
use function reset;
use function rtrim;
use function strlen;
use function strtolower;
use function trim;

use const FILTER_VALIDATE_IP;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

/**
 * One chat-completions call to the configured endpoint (`POST {base_url}/chat/completions`), with every outbound
 * protection in this class:
 *
 * - The base URL is env-only (never from the database, a document or a user) and gets a fixed path suffix. It must be
 *   https; plain http only with both env-only switches `allow_http` and `allow_private`, and only when the checked
 *   address is private or loopback (a server on the host's own network; a public host over http is refused with
 *   `unsafe_url` whatever the switches say). User info, query and fragment are refused.
 * - A dedicated outbound URL guard checks the URL on every call: private and loopback addresses only with its own
 *   env-only `allow_private`, cloud metadata never. The address it checked is pinned (`resolve`), so a second DNS
 *   answer cannot rebind the connection, and environment proxies are ignored (a proxy would bypass the pin).
 * - No redirect is followed (`max_redirects: 0`): a 3xx answer fails the call, so neither the document nor the API
 *   key ever reaches another host.
 * - One total time limit (`timeout`) bounds the whole call; the answer is streamed and the call is cut as soon as it
 *   is larger than `max_response_bytes` (a declared larger `Content-Length` is refused before reading).
 * - Failures carry a static reason only; the HTTP client's exception is never chained (its message may echo the URL
 *   or headers). The API key travels only in the `Authorization` header of this request.
 *
 * Stateless: the guard, the client and the options are per call (FrankenPHP worker mode).
 */
final readonly class OpenAiCompatibleClient
{
    /** Path appended to the base URL. */
    public const PATH = '/chat/completions';

    /**
     * @param OutboundUrlGuardInterface $guard dedicated guard instance (its own `allow_private`)
     * @param string|null $baseUrl endpoint base URL (env-only), null when not configured
     * @param bool $allowPrivate env-only `allow_private` (the guard's switch; also needed for plain http)
     * @param bool $allowHttp env-only `allow_http` (plain http, only together with `allowPrivate`)
     * @param float $timeout total seconds of one call
     * @param int $maxResponseBytes largest answer read
     */
    public function __construct(
        private HttpClientInterface $http,
        private OutboundUrlGuardInterface $guard,
        private ?string $baseUrl,
        private bool $allowPrivate = false,
        private bool $allowHttp = false,
        private float $timeout = 180.0,
        private int $maxResponseBytes = 4194304,
    ) {
    }

    /**
     * The endpoint URL, or null when the base URL is missing or not allowed (scheme, user info, query, fragment).
     * Checks the form only: the network policy is the guard's, on every call.
     */
    public function endpoint(): ?string
    {
        $base  = trim((string) $this->baseUrl);
        $parts = $base === '' ? false : parse_url($base);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && !($scheme === 'http' && $this->allowHttp && $this->allowPrivate)) {
            return null;
        }

        return rtrim($base, '/') . self::PATH;
    }

    /**
     * Sends one request body and returns the decoded answer envelope.
     *
     * @param array<string, mixed> $body chat-completions request
     * @param string|null $apiKey bearer token, null for an endpoint without one
     *
     * @throws EngineFailedException with a static reason
     *
     * @return array<array-key, mixed>
     */
    public function complete(array $body, #[SensitiveParameter] ?string $apiKey): array
    {
        $url = $this->endpoint() ?? throw new EngineFailedException('unavailable', false, null, false);
        try {
            $pin = $this->guard->httpClientOptions($url);
        } catch (UnsafeOutboundUrlException) {
            throw new EngineFailedException('unsafe_url', false, null, false);
        }
        if (!self::cleartextAllowed($url, $pin['resolve'] ?? [])) {
            throw new EngineFailedException('unsafe_url', false, null, false);
        }
        try {
            $payload = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException) {
            throw new EngineFailedException('invalid_request', false, null, false);
        }
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
        if ($apiKey !== null) {
            $headers['Authorization'] = 'Bearer ' . $apiKey;
        }

        try {
            $response = $this->http->request('POST', $url, [
                'headers'       => $headers,
                'body'          => $payload,
                'max_redirects' => 0,
                'timeout'       => $this->timeout,
                'max_duration'  => $this->timeout,
                'no_proxy'      => '*',
                'resolve'       => $pin['resolve'] ?? [],
            ]);
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                $response->cancel();

                throw new EngineFailedException(self::statusReason($status), self::transientStatus($status), null, true);
            }
            $length = $response->getHeaders(false)['content-length'][0] ?? null;
            if (is_numeric($length) && $this->maxResponseBytes < (int) $length) {
                $response->cancel();

                throw new EngineFailedException('too_large', false, null, true);
            }
            $content = '';
            foreach ($this->http->stream($response) as $chunk) {
                $content .= $chunk->getContent();
                if ($this->maxResponseBytes < strlen($content)) {
                    $response->cancel();

                    throw new EngineFailedException('too_large', false, null, true);
                }
            }
        } catch (TimeoutExceptionInterface) {
            throw new EngineFailedException('timeout', true, null, true);
        } catch (TransportExceptionInterface) {
            throw new EngineFailedException('connection', true, null, false);
        }

        try {
            $envelope = json_decode($content, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new EngineFailedException('invalid_output', false, null, true);
        }

        return is_array($envelope) ? $envelope : throw new EngineFailedException('invalid_output', false, null, true);
    }

    /**
     * Whether the call may go out: always over https; over plain http only when the address the guard checked (the
     * pinned address, or the literal host) is not globally reachable (private, loopback, unique-local…) and is no
     * cloud metadata address (ZNT-L2). `allow_private` only allows a private answer of the guard, it does not require
     * one, so a public host is refused here even with both switches on. The address is classified by the guard's own
     * {@see PrivateNetworkTarget}, which reads IPv4 embedded in mapped (`::ffff:8.8.8.8`, `::ffff:808:808`), NAT64 and
     * 6to4 IPv6 as that IPv4 (ZNT-v-L1).
     *
     * @param array<string, string> $resolve the guard's pin (`host => address`), empty for a literal address
     */
    private static function cleartextAllowed(string $url, array $resolve): bool
    {
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'http') {
            return true;
        }
        $address = $resolve === [] ? trim((string) parse_url($url, PHP_URL_HOST), '[]') : reset($resolve);

        return filter_var($address, FILTER_VALIDATE_IP) !== false
            && PrivateNetworkTarget::isBlockedIp($address)
            && !PrivateNetworkTarget::isCloudMetadataIp($address);
    }

    /**
     * Static reason of a non-2xx status.
     */
    private static function statusReason(int $status): string
    {
        return match (true) {
            $status >= 300 && $status < 400 => 'redirect',
            $status === 408                 => 'timeout',
            $status === 429                 => 'rate_limited',
            $status >= 500                  => 'provider_error',
            default                         => 'rejected',
        };
    }

    /**
     * Whether a later retry may succeed after that status.
     */
    private static function transientStatus(int $status): bool
    {
        return $status === 408 || $status === 429 || $status >= 500;
    }
}
