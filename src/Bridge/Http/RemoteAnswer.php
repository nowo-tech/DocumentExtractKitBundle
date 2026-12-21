<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Bridge\Http;

/**
 * The answer of one {@see RemoteCall}: a 2xx answer with its whole body (within the size cap), or an error status with
 * an empty body (error bodies are never read).
 */
final readonly class RemoteAnswer
{
    /**
     * @param array<string, list<string>> $headers response headers by lower-case name
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $content,
    ) {
    }

    /**
     * Whether the status is 2xx.
     */
    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
