<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

use function str_replace;

/**
 * A real transport (curl or native) that sends the engines' configured hosts to a local server: the Claude engine
 * takes https URLs only, and the target can change between two calls.
 */
final class RoutedHttpClient implements HttpClientInterface
{
    /** The hosts the tests configure. */
    public const HOSTS = ['https://model.test.invalid', 'http://127.0.0.1:9/'];

    /**
     * @param array<string, mixed>|null $extra replaces the caller's `extra` option when given
     */
    public function __construct(private readonly HttpClientInterface $inner, public string $target, private readonly ?array $extra = null)
    {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if ($this->extra !== null) {
            $options['extra'] = $this->extra;
        }

        return $this->inner->request($method, str_replace(self::HOSTS, [$this->target, $this->target . '/'], $url), $options);
    }

    public function stream(iterable|ResponseInterface $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->inner->stream($responses, $timeout);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        return new self($this->inner->withOptions($options), $this->target, $this->extra);
    }
}
