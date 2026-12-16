<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller;

/**
 * Display options of the review pages (`ui.*`).
 */
final readonly class UiOptions
{
    /**
     * @param string|null $layout base layout (null: UiKit's admin layout)
     */
    public function __construct(
        public ?string $layout = null,
        public int $perPage = 25,
        public bool $breadcrumbs = true,
    ) {
    }
}
