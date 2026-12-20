<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller;

use function array_map;
use function in_array;
use function preg_match;
use function strtolower;
use function trim;

/**
 * Options of the REST API (`api.*`).
 */
final readonly class ApiOptions
{
    /** @var list<string> lower-case schemes allowed in the `Authorization` header */
    private array $schemes;

    /**
     * @param bool $requireAuthorizationHeader answer 401 to a request without an `Authorization` header (Q-DX2-2)
     * @param int $perPage default and largest page of the list endpoint
     * @param list<string> $allowedAuthSchemes schemes the `Authorization` header may use (`api.allowed_auth_schemes`,
     *                                         ZNT-L3); any other scheme answers 401
     */
    public function __construct(
        public bool $requireAuthorizationHeader = true,
        public int $perPage = 50,
        array $allowedAuthSchemes = ['Bearer'],
    ) {
        $this->schemes = array_map(strtolower(...), $allowedAuthSchemes);
    }

    /**
     * Whether an `Authorization` header value names an allowed scheme (its first token, case-insensitive). Schemes a
     * browser sends on its own (Basic, Digest, Negotiate) must not be allowed: they would let a cross-site form in.
     */
    public function allowsScheme(string $authorization): bool
    {
        return preg_match('/\A([!#$%&\'*+.^_`|~0-9A-Za-z-]+)(?:\s|\z)/', trim($authorization), $m) === 1
            && in_array(strtolower($m[1]), $this->schemes, true);
    }
}
