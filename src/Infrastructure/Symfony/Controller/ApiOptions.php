<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller;

/**
 * Options of the REST API (`api.*`).
 */
final readonly class ApiOptions
{
    /**
     * @param bool $requireAuthorizationHeader answer 401 to a request without an `Authorization` header (Q-DX2-2)
     * @param int $perPage default and largest page of the list endpoint
     */
    public function __construct(
        public bool $requireAuthorizationHeader = true,
        public int $perPage = 50,
    ) {
    }
}
