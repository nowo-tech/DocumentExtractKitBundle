<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Bridge\Anthropic;

use Nowo\DocumentExtractKitBundle\Bridge\Http\RemoteCall;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

use function array_values;

/**
 * The PSR-18 transport the bundle gives the Claude SDK: every request is one {@see RemoteCall} (total time limit, no
 * redirect, capped answer). A 3xx answer fails here, before the SDK sees it: the SDK follows redirects itself and would
 * send the document to the new address. Its {@see EngineFailedException} passes through the SDK unchanged.
 */
final readonly class AnthropicTransport implements ClientInterface
{
    /** Largest answer read, in bytes. */
    public const MAX_RESPONSE = 4194304;

    /** Response headers the SDK reads. */
    private const HEADERS = ['content-type', 'request-id'];

    /**
     * @param RemoteCall $call one bounded call, with the time limit and {@see self::MAX_RESPONSE}
     */
    public function __construct(
        private RemoteCall $call,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
    ) {
    }

    /**
     * {@inheritDoc}
     *
     * @throws EngineFailedException
     */
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[(string) $name] = array_values($values);
        }
        $answer   = $this->call->send($request->getMethod(), (string) $request->getUri(), $headers, (string) $request->getBody());
        $response = $this->responses->createResponse($answer->status)->withBody($this->streams->createStream($answer->content));
        foreach (self::HEADERS as $name) {
            if (isset($answer->headers[$name])) {
                $response = $response->withHeader($name, $answer->headers[$name]);
            }
        }

        return $response;
    }
}
