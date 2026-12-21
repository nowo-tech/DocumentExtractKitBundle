<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Bridge\Http;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use SensitiveParameter;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

use function defined;
use function hrtime;
use function is_numeric;
use function max;
use function strlen;

use const CURLOPT_FRESH_CONNECT;

/**
 * One bounded HTTP call of a remote engine, the same rules for every engine:
 *
 * - One total time limit, also the longest silence allowed: a model sends no byte while it generates.
 * - No redirect is followed: any 3xx fails with `redirect`, so the document reaches the configured host only.
 * - The answer is read up to a size cap; the body of an error status is not read at all.
 * - A failure says whether the provider may have received the call ({@see EngineFailedException::$reachedProvider}).
 *   Only a call that never got a connection did not reach it; when that cannot be known the call counts, so a cut or
 *   dropped call keeps its place in the daily cap.
 * - Every call opens its own connection (curl): a connection kept from an earlier call may be dead, and curl would then
 *   silently send the request a second time inside one budget reservation.
 *
 * Failures carry a static reason; the HTTP client's exception is never chained (its message may echo the URL or
 * headers). Stateless.
 */
final readonly class RemoteCall
{
    /** Share of the time limit after which a cut is a timeout: the clocks of the transport and of PHP differ a little. */
    private const TIME_USED = 0.95;

    /** Transfer figures that are above zero only once there is a connection (`request_size`: also a reused one). */
    private const CONNECTED = ['connect_time', 'request_size', 'size_upload', 'starttransfer_time'];

    /**
     * @param float $timeout total seconds of the call
     * @param int $maxResponseBytes largest answer read
     */
    public function __construct(
        private HttpClientInterface $http,
        private float $timeout,
        private int $maxResponseBytes,
    ) {
    }

    /**
     * Sends the request and reads the answer.
     *
     * @param array<string, list<string>|string> $headers
     * @param array<string, mixed> $options further HttpClient options (the limits of this class win)
     *
     * @throws EngineFailedException `redirect`, `too_large`, `timeout` or `connection`
     */
    public function send(string $method, string $url, #[SensitiveParameter] array $headers, #[SensitiveParameter] string $body, array $options = []): RemoteAnswer
    {
        $started  = hrtime(true);
        $response = null;
        try {
            $response = $this->http->request($method, $url, [
                'headers'       => $headers,
                'body'          => $body,
                'max_redirects' => 0,
                'timeout'       => $this->timeout,
                'max_duration'  => $this->timeout,
                'buffer'        => false,
                'extra'         => defined('CURLOPT_FRESH_CONNECT') ? ['curl' => [CURLOPT_FRESH_CONNECT => true]] : [],
            ] + $options);

            return $this->read($response);
        } catch (TransportExceptionInterface $e) {
            // The client itself refused the request (a name that does not resolve): there is no response to ask.
            if (!$response instanceof ResponseInterface || !self::connected($response)) {
                throw new EngineFailedException('connection', true, null, false);
            }
            // The transport's own clock first: it is the one that ended the call.
            $total    = $response->getInfo('total_time');
            $elapsed  = max(is_numeric($total) ? (float) $total : 0.0, (hrtime(true) - $started) / 1e9);
            $timedOut = $e instanceof TimeoutExceptionInterface || $elapsed >= $this->timeout * self::TIME_USED;

            throw new EngineFailedException($timedOut ? 'timeout' : 'connection', true, null, true);
        }
    }

    /**
     * Reads the answer within the size cap.
     *
     * @throws EngineFailedException|TransportExceptionInterface
     */
    private function read(ResponseInterface $response): RemoteAnswer
    {
        $status  = $response->getStatusCode();
        $headers = $response->getHeaders(false);
        if ($status >= 300 && $status < 400) {
            $response->cancel();

            throw new EngineFailedException('redirect', false, null, true);
        }
        if ($status < 200 || $status >= 400) {
            $response->cancel();

            return new RemoteAnswer($status, $headers, '');
        }
        $length  = $headers['content-length'][0] ?? null;
        $content = '';
        $tooLong = is_numeric($length) && $this->maxResponseBytes < (int) $length;
        if (!$tooLong) {
            foreach ($this->http->stream($response) as $chunk) {
                $content .= $chunk->getContent();
                if ($this->maxResponseBytes < strlen($content)) {
                    $tooLong = true;
                    break;
                }
            }
        }
        if ($tooLong) {
            $response->cancel();

            throw new EngineFailedException('too_large', false, null, true);
        }

        return new RemoteAnswer($status, $headers, $content);
    }

    /**
     * Whether the failed call had a connection. A transport that does not say counts as connected.
     */
    private static function connected(ResponseInterface $response): bool
    {
        foreach (self::CONNECTED as $figure) {
            $value = $response->getInfo($figure);
            if (is_numeric($value) && $value > 0) {
                return true;
            }
        }

        return $response->getInfo('connect_time') === null;
    }
}
