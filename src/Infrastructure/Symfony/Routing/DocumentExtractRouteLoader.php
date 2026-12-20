<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Routing;

use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractController;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function rtrim;
use function str_contains;

/**
 * Routes of the review pages under `ui.path_prefix` (import them with `type: nowo_document_extract_kit`). No route
 * while `ui.enabled` is false.
 */
final class DocumentExtractRouteLoader extends Loader
{
    /** The resource type. */
    public const TYPE = 'nowo_document_extract_kit';

    /** Route name prefix. */
    public const PREFIX = 'nowo_document_extract_kit_';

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
        'link'       => ['/{id}/link', 'link', ['POST']],
        'unlink'     => ['/{id}/unlink', 'unlink', ['POST']],
    ];

    /** Placeholder patterns. */
    private const REQUIREMENTS = [
        'id'         => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}',
        'type'       => '[a-z][a-z0-9_]{0,31}',
        'format'     => '[a-z][a-z0-9_]{0,31}',
        'collection' => '[a-z][a-z0-9_]{0,31}',
        'index'      => '0|[1-9][0-9]{0,4}',
    ];

    /**
     * @param string|null $prefix the path prefix, or null when the UI is off
     */
    public function __construct(private readonly ?string $prefix = null, ?string $env = null)
    {
        parent::__construct($env);
    }

    /**
     * {@inheritDoc}
     */
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        if ($this->prefix === null) {
            return $routes;
        }
        $prefix = rtrim($this->prefix, '/');
        foreach (self::PAGES as $page => [$suffix, $method, $methods]) {
            $path         = ($prefix . $suffix) === '' ? '/' : $prefix . $suffix;
            $requirements = [];
            foreach (self::REQUIREMENTS as $name => $pattern) {
                if (str_contains($path, '{' . $name . '}')) {
                    $requirements[$name] = $pattern;
                }
            }
            $routes->add(self::PREFIX . $page, new Route($path, ['_controller' => DocumentExtractController::class . '::' . $method], $requirements, [], '', [], $methods));
        }

        return $routes;
    }

    /**
     * {@inheritDoc}
     */
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === self::TYPE;
    }
}
