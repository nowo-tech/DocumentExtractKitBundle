<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Ui;

use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractApiController;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractController;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Routing\DocumentExtractRouteLoader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The route loader: no route while the pages are off, every page under the prefix with id / type / format patterns.
 */
#[CoversClass(DocumentExtractRouteLoader::class)]
final class RouteLoaderTest extends TestCase
{
    #[Test]
    public function noRouteWhileThePagesAreOff(): void
    {
        $loader = new DocumentExtractRouteLoader();

        self::assertTrue($loader->supports('.', 'nowo_document_extract_kit'));
        self::assertFalse($loader->supports('.', 'annotation'));
        self::assertCount(0, $loader->load('.'));
    }

    #[Test]
    public function everyPageIsRoutedUnderThePrefix(): void
    {
        $routes = (new DocumentExtractRouteLoader('/docs/', 'test'))->load('.', 'nowo_document_extract_kit');

        self::assertCount(15, $routes);
        $match = $routes->get('nowo_document_extract_kit_match');
        self::assertSame(['/docs/{id}/matches/{related}/{decision}', ['POST']], [$match?->getPath(), $match?->getMethods()]);
        self::assertSame(['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}', 'related' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}', 'decision' => 'confirm|reject'], $match?->getRequirements());
        self::assertSame(['/docs/{id}/reopen', ['POST']], [$routes->get('nowo_document_extract_kit_reopen')?->getPath(), $routes->get('nowo_document_extract_kit_reopen')?->getMethods()]);
        $index = $routes->get('nowo_document_extract_kit_index');
        self::assertSame('/docs', $index?->getPath());
        self::assertSame(['GET'], $index->getMethods());
        self::assertSame(DocumentExtractController::class . '::index', $index->getDefault('_controller'));
        $upload = $routes->get('nowo_document_extract_kit_upload');
        self::assertSame(['GET', 'POST'], $upload?->getMethods());
        $export = $routes->get('nowo_document_extract_kit_export');
        self::assertSame('/docs/export/{type}.{format}', $export?->getPath());
        self::assertSame(['type' => '[a-z][a-z0-9_]{0,31}', 'format' => '[a-z][a-z0-9_]{0,31}'], $export->getRequirements());
        self::assertSame(['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'], $routes->get('nowo_document_extract_kit_approve')?->getRequirements());
        self::assertSame(['POST'], $routes->get('nowo_document_extract_kit_unlink')?->getMethods());
        $edit = $routes->get('nowo_document_extract_kit_row_edit');
        self::assertSame('/docs/{id}/rows/{collection}/{index}/edit', $edit?->getPath());
        self::assertSame(['GET', 'POST'], $edit->getMethods());
        self::assertSame(DocumentExtractController::class . '::editRow', $edit->getDefault('_controller'));
        self::assertSame(['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}', 'collection' => '[a-z][a-z0-9_]{0,31}', 'index' => '0|[1-9][0-9]{0,4}'], $edit->getRequirements());
        self::assertSame('/docs/{id}/rows/{collection}/add', $routes->get('nowo_document_extract_kit_row_add')?->getPath());
        self::assertSame('/docs/{id}/rows/{collection}/{index}/remove', $routes->get('nowo_document_extract_kit_row_remove')?->getPath());
    }

    #[Test]
    public function aRootPrefixMountsTheListAtTheRoot(): void
    {
        $routes = (new DocumentExtractRouteLoader('/'))->load('.');

        self::assertSame('/', $routes->get('nowo_document_extract_kit_index')?->getPath());
        self::assertSame('/{id}', $routes->get('nowo_document_extract_kit_show')?->getPath());
    }

    #[Test]
    public function theApiRoutesAreVersionedUnderTheHostPrefixAndStateless(): void
    {
        $loader = new DocumentExtractRouteLoader(null, 'test', '/api/');
        self::assertTrue($loader->supports('.', 'nowo_document_extract_kit_api'));
        self::assertCount(0, $loader->load('.', 'nowo_document_extract_kit'), 'the pages stay off');

        $routes = $loader->load('.', 'nowo_document_extract_kit_api');
        self::assertCount(12, $routes);
        self::assertSame(['GET'], $routes->get('nowo_document_extract_kit_api_matches')?->getMethods());
        self::assertSame('/api/document-extract/v1/documents/{id}/matches/{related}/{decision}', $routes->get('nowo_document_extract_kit_api_match')?->getPath());
        self::assertSame('/api/document-extract/v1/documents/{id}/reopen', $routes->get('nowo_document_extract_kit_api_reopen')?->getPath());
        $list = $routes->get('nowo_document_extract_kit_api_list');
        self::assertSame('/api/document-extract/v1/documents', $list?->getPath());
        self::assertSame(['GET'], $list->getMethods());
        self::assertTrue($list->getDefault('_stateless'));
        self::assertSame(DocumentExtractApiController::class . '::list', $list->getDefault('_controller'));
        self::assertSame([], $list->getRequirements());
        $unlink = $routes->get('nowo_document_extract_kit_api_unlink');
        self::assertSame('/api/document-extract/v1/documents/{id}/subjects', $unlink?->getPath());
        self::assertSame(['DELETE'], $unlink->getMethods());
        self::assertSame(['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'], $unlink->getRequirements());
        self::assertSame(['PATCH'], $routes->get('nowo_document_extract_kit_api_patch')?->getMethods());
        self::assertNull($routes->get('nowo_document_extract_kit_api_source'), 'Q-DX2-1: no source download');
    }

    #[Test]
    public function noApiRouteWhileTheApiIsOff(): void
    {
        self::assertCount(0, (new DocumentExtractRouteLoader('/docs'))->load('.', 'nowo_document_extract_kit_api'));
    }
}
