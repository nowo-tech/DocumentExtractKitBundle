<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Closure;
use LogicException;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

use function array_shift;
use function is_array;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * A PSR-18 client for SDK tests (no network): answers recorded responses in order — a response, a throwable to
 * throw, or a closure of the request — and records the requests with their bodies.
 */
final class RecordingHttpClient implements ClientInterface
{
    /** @var list<(Closure(RequestInterface): (ResponseInterface|Throwable))|ResponseInterface|Throwable> */
    public array $answers = [];

    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<string> */
    public array $bodies = [];

    /**
     * A JSON response.
     *
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    public static function json(int $status, array $body, array $headers = []): ResponseInterface
    {
        return new Response($status, ['Content-Type' => 'application/json', 'request-id' => 'req_test'] + $headers, json_encode($body, JSON_THROW_ON_ERROR));
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $this->bodies[]   = (string) $request->getBody();
        $answer           = array_shift($this->answers) ?? throw new LogicException('No recorded response left.');
        if ($answer instanceof Closure) {
            $answer = $answer($request);
        }
        if ($answer instanceof Throwable) {
            throw $answer;
        }

        return $answer;
    }

    /**
     * The decoded JSON body of the n-th request.
     *
     * @return array<string, mixed>
     */
    public function body(int $n = 0): array
    {
        $decoded = json_decode($this->bodies[$n] ?? 'null', true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new LogicException('Not a JSON object.');
        }

        $object = [];
        foreach ($decoded as $key => $value) {
            $object[(string) $key] = $value;
        }

        return $object;
    }
}
