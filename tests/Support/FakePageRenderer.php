<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfPageRendererInterface;

/**
 * {@see PdfPageRendererInterface} answering fixed page images (or a failure) and recording its calls.
 */
final class FakePageRenderer implements PdfPageRendererInterface
{
    /** @var list<array{string, int}> */
    public array $calls = [];

    /**
     * @param EngineFailedException|list<string> $pages
     */
    public function __construct(public array|EngineFailedException $pages = ['PAGE-1'], public bool $available = true)
    {
    }

    public function renderPng(string $pdf, int $maxPages): array
    {
        $this->calls[] = [$pdf, $maxPages];
        if ($this->pages instanceof EngineFailedException) {
            throw $this->pages;
        }

        return $this->pages;
    }

    public function available(): bool
    {
        return $this->available;
    }
}
