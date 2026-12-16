<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use InvalidArgumentException;

use function max;

/**
 * What {@see PdfInspectorInterface} read: the page count and the sizes (width, height in PostScript points, 1/72
 * inch) of the first pages it was asked for.
 */
final readonly class PdfFacts
{
    /**
     * @param int $pages page count, at least 1
     * @param list<array{float, float}> $pageSizes width and height of the inspected pages, in points
     *
     * @throws InvalidArgumentException
     */
    public function __construct(public int $pages, public array $pageSizes = [])
    {
        if ($pages < 1) {
            throw new InvalidArgumentException('A PDF has at least one page.');
        }
    }

    /**
     * The longest side of the inspected pages, in points (0 when no size is known).
     */
    public function largestSide(): float
    {
        $side = 0.0;
        foreach ($this->pageSizes as [$width, $height]) {
            $side = max($side, $width, $height);
        }

        return $side;
    }
}
