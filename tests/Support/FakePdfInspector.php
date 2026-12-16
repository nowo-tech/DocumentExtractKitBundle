<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Port\PdfFacts;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfInspectorInterface;

use function file_get_contents;
use function max;
use function preg_match_all;

/**
 * {@see PdfInspectorInterface} for tests: a fixed answer, or (by default) the page objects of the test PDFs built by
 * {@see Files::pdf()}, as A4 pages. Records the inspected paths.
 */
final class FakePdfInspector implements PdfInspectorInterface
{
    /** @var list<array{string, int}> */
    public array $inspected = [];

    /**
     * @param false|PdfFacts|null $answer fixed answer (null: unreadable); false counts the page objects
     * @param bool $available what {@see self::available()} answers
     */
    public function __construct(public PdfFacts|false|null $answer = false, public bool $available = true)
    {
    }

    public function available(): bool
    {
        return $this->available;
    }

    public function inspect(string $path, int $sizes = 1): ?PdfFacts
    {
        $this->inspected[] = [$path, $sizes];
        if ($this->answer !== false) {
            return $this->answer;
        }
        $pages = max(1, (int) preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', (string) file_get_contents($path)));

        return new PdfFacts($pages, [[595.0, 842.0]]);
    }
}
