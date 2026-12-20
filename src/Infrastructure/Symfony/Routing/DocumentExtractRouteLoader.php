<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Routing;

use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractApiController;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractController;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function rtrim;
use function str_contains;

/**
 * Routes of the review pages under `ui.path_prefix` (import them with `type: nowo_document_extract_kit`) and of the
 * REST API under `api.path_prefix` + `/document-extract/v1` (import them with `type: nowo_document_extract_kit_api`).
 * No route while `ui.enabled` / `api.enabled` is false. API routes are stateless (`_stateless`: a session use on them
 * is reported by the framework).
 */
final class DocumentExtractRouteLoader extends Loader
{
    /** The resource type. */
    public const TYPE = 'nowo_document_extract_kit';

    /** The resource type of the REST API routes. */
    public const API_TYPE = 'nowo_document_extract_kit_api';

    /** Route name prefix. */
    public const PREFIX = 'nowo_document_extract_kit_';

    /** Route name prefix of the REST API. */
    public const API_PREFIX = 'nowo_document_extract_kit_api_';

    /** Path of the REST API under `api.path_prefix` (REQ API versioning: `/<segment>/v<N>`). */
    public const API_PATH = '/document-extract/v1';

    /** name => [path suffix, controller method, HTTP methods]. */
    private const PAGES = [
        'index'      => ['', 'index', ['GET']],
        'upload'     => ['/upload', 'upload', ['GET', 'POST']],
        'export'     => ['/export/{type}.{format}', 'export', ['GET']],
        'show'       => ['/{id}', 'show', ['GET']],
        'source'     => ['/{id}/source', 'source', ['GET']],
        'correct'    => ['/{id}/correct', 'correct', ['POST']],
        'row_add'    => ['/{id}/rows/{collection}/add', 'addRow', ['GET', 'POST']],
        'row_edit'   => ['/{id}/rows/{collection}/{index}/edit', 'editRow', ['GET', 'POST']],
        'row_remove' => ['/{id}/rows/{collection}/{index}/remove', 'removeRow', ['GET', 'POST']],
        'approve'    => ['/{id}/approve', 'approve', ['POST']],
        'reject'     => ['/{id}/reject', 'reject', ['POST']],
        'reopen'     => ['/{id}/reopen', 'reopen', ['POST']],
        'link'       => ['/{id}/link', 'link', ['POST']],
        'unlink'     => ['/{id}/unlink', 'unlink', ['POST']],
        'match'      => ['/{id}/matches/{related}/{decision}', 'match', ['POST']],
    ];

    /** name => [path suffix, API controller method, HTTP methods] (Q-DX2-1: no source download). */
    private const API = [
        'list'    => ['/documents', 'list', ['GET']],
        'create'  => ['/documents', 'create', ['POST']],
        'show'    => ['/documents/{id}', 'show', ['GET']],
        'patch'   => ['/documents/{id}', 'patch', ['PATCH']],
        'result'  => ['/documents/{id}/result', 'result', ['GET']],
        'approve' => ['/documents/{id}/approve', 'approve', ['POST']],
        'reject'  => ['/documents/{id}/reject', 'reject', ['POST']],
        'reopen'  => ['/documents/{id}/reopen', 'reopen', ['POST']],
        'link'    => ['/documents/{id}/subjects', 'link', ['POST']],
        'unlink'  => ['/documents/{id}/subjects', 'unlink', ['DELETE']],
        'matches' => ['/documents/{id}/matches', 'matches', ['GET']],
        'match'   => ['/documents/{id}/matches/{related}/{decision}', 'match', ['POST']],
    ];

    /** Placeholder patterns. */
    private const REQUIREMENTS = [
        'id'         => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}',
        'type'       => '[a-z][a-z0-9_]{0,31}',
        'format'     => '[a-z][a-z0-9_]{0,31}',
        'collection' => '[a-z][a-z0-9_]{0,31}',
        'index'      => '0|[1-9][0-9]{0,4}',
        'related'    => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}',
        'decision'   => 'confirm|reject',
    ];

    /**
     * @param string|null $prefix the path prefix, or null when the UI is off
     * @param string|null $apiPrefix the host API prefix, or null when the API is off
     */
    public function __construct(private readonly ?string $prefix = null, ?string $env = null, private readonly ?string $apiPrefix = null)
    {
        parent::__construct($env);
    }

    /**
     * {@inheritDoc}
     */
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        if ($type === self::API_TYPE) {
            return $this->api($routes);
        }
        if ($this->prefix === null) {
            return $routes;
        }
        $prefix = rtrim($this->prefix, '/');
        foreach (self::PAGES as $page => [$suffix, $method, $methods]) {
            $path = ($prefix . $suffix) === '' ? '/' : $prefix . $suffix;
            $routes->add(self::PREFIX . $page, new Route($path, ['_controller' => DocumentExtractController::class . '::' . $method], self::requirements($path), [], '', [], $methods));
        }

        return $routes;
    }

    /**
     * {@inheritDoc}
     */
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === self::TYPE || $type === self::API_TYPE;
    }

    /**
     * The REST API routes (none while the API is off).
     */
    private function api(RouteCollection $routes): RouteCollection
    {
        if ($this->apiPrefix === null) {
            return $routes;
        }
        $base = rtrim($this->apiPrefix, '/') . self::API_PATH;
        foreach (self::API as $name => [$suffix, $method, $methods]) {
            $path = $base . $suffix;
            $routes->add(self::API_PREFIX . $name, new Route(
                $path,
                ['_controller' => DocumentExtractApiController::class . '::' . $method, '_stateless' => true, '_format' => 'json'],
                self::requirements($path),
                [],
                '',
                [],
                $methods,
            ));
        }

        return $routes;
    }

    /**
     * The placeholder patterns of a path.
     *
     * @return array<string, string>
     */
    private static function requirements(string $path): array
    {
        $requirements = [];
        foreach (self::REQUIREMENTS as $name => $pattern) {
            if (str_contains($path, '{' . $name . '}')) {
                $requirements[$name] = $pattern;
            }
        }

        return $requirements;
    }
}
