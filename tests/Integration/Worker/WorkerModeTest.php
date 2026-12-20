<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Worker;

use Nowo\DocumentExtractKitBundle\Application\IntakeRequest;
use Nowo\DocumentExtractKitBundle\Application\IntakeService;
use Nowo\DocumentExtractKitBundle\Bridge\OpenAiCompatible\OpenAiCompatibleExtractor;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractApiController;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractController;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\DocumentExtractGuard;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\SecurityActorResolver;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\HostSettingsProvider;
use Nowo\DocumentExtractKitBundle\Tests\Integration\KernelTestCase;
use Nowo\DocumentExtractKitBundle\Tests\Integration\Ui\RowPagesTest;
use Nowo\DocumentExtractKitBundle\Tests\Support\Files;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_filter;
use function array_map;
use function array_values;
use function dirname;
use function gc_collect_cycles;
use function is_string;
use function json_encode;
use function memory_get_usage;
use function str_starts_with;
use function substr_count;

use const JSON_THROW_ON_ERROR;

/**
 * Worker mode (FrankenPHP, kernel kept alive, no services reset): requests of different users and tenants on one
 * booted kernel never see each other's actor, tenant or documents, a rotated local model key is used by the next call,
 * and memory stays flat over many requests.
 */
#[CoversClass(DocumentExtractController::class)]
#[CoversClass(DocumentExtractApiController::class)]
#[CoversClass(DocumentExtractGuard::class)]
#[CoversClass(SecurityActorResolver::class)]
#[CoversClass(OpenAiCompatibleExtractor::class)]
final class WorkerModeTest extends KernelTestCase
{
    #[Test]
    public function requestsOnOneKernelDoNotLeakActorsOrTenants(): void
    {
        $this->boot(['ui' => ['enabled' => true], 'tenant' => ['resolver' => 'test.tenant_resolver']], ['ui' => true]);
        $this->seed(1, tenant: 'acme', uploader: 'alice');
        $this->seed(2, tenant: 'acme', uploader: 'alice');
        $this->seed(3, tenant: 'beta', uploader: 'bob');

        $acme = $this->request('alice', 'acme', '/document-extract');
        self::assertSame(200, $acme->getStatusCode());
        self::assertSame(2, substr_count((string) $acme->getContent(), 'data-testid="document-extract-row-link"'));
        $beta = $this->request('bob', 'beta', '/document-extract');
        self::assertSame(1, substr_count((string) $beta->getContent(), 'data-testid="document-extract-row-link"'));
        self::assertStringNotContainsString(self::docId(1)->value, (string) $beta->getContent());
        self::assertSame(404, $this->request('bob', 'beta', '/document-extract/' . self::docId(1)->value)->getStatusCode());
        self::assertSame(404, $this->request('bob', null, '/document-extract')->getStatusCode(), 'no tenant left over');
        self::assertSame(401, $this->request(null, 'acme', '/document-extract')->getStatusCode(), 'no user left over');

        $this->request('alice', 'acme', '/document-extract/' . self::docId(1)->value . '/source');
        $this->request('bob', 'beta', '/document-extract/' . self::docId(3)->value . '/source');
        $views = $this->audit()->of(AuditEntry::SOURCE_VIEW);
        self::assertSame([['alice', 'acme'], ['bob', 'beta']], array_map(static fn (AuditEntry $e): array => [$e->actor->value, $e->tenant->value], $views));
    }

    #[Test]
    public function rowDialogsOnOneKernelKeepNeitherTenantNorDialogMode(): void
    {
        $this->boot(['ui' => ['enabled' => true], 'tenant' => ['resolver' => 'test.tenant_resolver']], ['ui' => true]);
        $invoice = RowPagesTest::invoice();
        $this->seed(1, type: 'invoice', payload: $invoice, tenant: 'acme', uploader: 'alice');
        $this->seed(3, type: 'invoice', payload: $invoice, tenant: 'beta', uploader: 'bob');
        $row = static fn (int $n): string => '/document-extract/' . self::docId($n)->value . '/rows/lines/1/edit';

        $dialog = $this->request('alice', 'acme', $row(1), ['HTTP_X_NOWO_DIALOG' => '1']);
        self::assertSame(200, $dialog->getStatusCode());
        self::assertStringNotContainsString('<html', (string) $dialog->getContent());
        self::assertSame(404, $this->request('bob', 'beta', $row(1))->getStatusCode(), 'another tenant never reaches the row');
        $page = $this->request('bob', 'beta', $row(3));
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('<html', (string) $page->getContent(), 'no dialog mode left over');
    }

    #[Test]
    public function apiRequestsOnOneKernelKeepNeitherActorNorTenantNorVersion(): void
    {
        $this->boot(['ui' => ['enabled' => true], 'api' => ['enabled' => true], 'tenant' => ['resolver' => 'test.tenant_resolver']], ['ui' => true, 'api' => true]);
        $this->seed(1, tenant: 'acme', uploader: 'alice');
        $this->seed(3, tenant: 'beta', uploader: 'bob');
        $api = '/api/document-extract/v1/documents';

        $acme = $this->request('alice', 'acme', $api);
        self::assertSame(200, $acme->getStatusCode());
        self::assertStringContainsString(self::docId(1)->value, (string) $acme->getContent());
        $beta = $this->request('bob', 'beta', $api);
        self::assertStringNotContainsString(self::docId(1)->value, (string) $beta->getContent());
        self::assertStringContainsString(self::docId(3)->value, (string) $beta->getContent());
        self::assertSame(404, $this->request('bob', 'beta', $api . '/' . self::docId(1)->value)->getStatusCode());
        self::assertSame('"v1"', $this->request('alice', 'acme', $api . '/' . self::docId(1)->value)->headers->get('ETag'));
        self::assertSame(401, $this->request(null, 'acme', $api)->getStatusCode(), 'no user left over');
        self::assertSame(404, $this->request('bob', null, $api)->getStatusCode(), 'no tenant left over');
    }

    #[Test]
    public function theLocalModelEngineReadsItsKeyPerCallOnOneKernel(): void
    {
        $container = $this->boot([
            'settings_provider' => 'test.host_settings',
            'remote'            => ['enabled' => true, 'tenants' => ['acme', 'beta']],
            'engines'           => [
                'tesseract'         => ['binary' => '/nonexistent/tesseract', 'pdftoppm' => '/nonexistent/pdftoppm'],
                'openai_compatible' => ['enabled' => true, 'base_url' => 'http://127.0.0.1:8080/v1', 'allow_private' => true, 'allow_http' => true],
            ],
        ], ['fake_llm' => true]);
        $headers = [];
        $answer  = json_encode(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode(['merchant' => ['name' => null, 'tax_id' => null, 'iban' => null, 'email' => null, 'country' => null], 'number' => null, 'date' => null, 'currency' => null, 'lines' => [], 'taxes' => [], 'tax_total' => null, 'total' => '1.00', 'payment_method' => null], JSON_THROW_ON_ERROR)]]]], JSON_THROW_ON_ERROR);
        $container->set('test.llm_http', new MockHttpClient(static function (string $method, string $url, array $options) use (&$headers, $answer): MockResponse {
            self::assertIsArray($options['headers']);
            $auth      = array_values(array_filter($options['headers'], static fn (mixed $h): bool => is_string($h) && str_starts_with($h, 'Authorization:')));
            $headers[] = $auth[0] ?? '(none)';

            return new MockResponse($answer);
        }));
        $settings = $this->service('test.host_settings', HostSettingsProvider::class);
        $files    = new Files();
        $intake   = $this->service(IntakeService::class, IntakeService::class);
        $upload   = static fn (string $tenant): ExtractionStatus => $intake->intake(new IntakeRequest(new TenantId($tenant), new ActorId('alice'), 'receipt', $files->png()))->status;

        try {
            $settings->keys['acme'] = 'local-test-key-a1';
            $upload('acme');
            $settings->keys['acme'] = 'local-test-key-a2';
            $upload('acme');
            $settings->keys['beta'] = 'local-test-key-b';
            $upload('beta');
            $settings->keys['acme'] = null;
            $upload('acme');
        } finally {
            $files->cleanUp();
        }

        self::assertSame(['Authorization: Bearer local-test-key-a1', 'Authorization: Bearer local-test-key-a2', 'Authorization: Bearer local-test-key-b', '(none)'], $headers);
    }

    /**
     * Multi-account Norma 43 files of two tenants on one kernel: each file's siblings carry its own tenant, uploader
     * and group, and a re-upload points every part at the earlier upload of the same tenant only.
     */
    #[Test]
    public function splitFilesOfTwoTenantsOnOneKernelStayApart(): void
    {
        $this->boot(['ui' => ['enabled' => true], 'api' => ['enabled' => true], 'tenant' => ['resolver' => 'test.tenant_resolver']], ['ui' => true, 'api' => true]);
        $intake = $this->service(IntakeService::class, IntakeService::class);
        $store  = $this->service(ExtractionStoreInterface::class, ExtractionStoreInterface::class);
        $file   = dirname(__DIR__, 2) . '/Fixtures/Files/norma43-multi.txt';
        $upload = static fn (string $tenant, string $actor): Extraction => $intake->intake(new IntakeRequest(new TenantId($tenant), new ActorId($actor), 'bank_statement', $file));

        $acme  = $upload('acme', 'alice');
        $beta  = $upload('beta', 'bob');
        $again = $upload('acme', 'alice');

        foreach ([[$acme, 'acme', 'alice'], [$beta, 'beta', 'bob'], [$again, 'acme', 'alice']] as [$first, $tenant, $actor]) {
            $parts = $store->splitGroup(new TenantId($tenant), $first->id);
            self::assertCount(3, $parts);
            foreach ($parts as $part) {
                self::assertSame([$tenant, $actor, ExtractionStatus::PendingReview], [$part->tenant->value, $part->uploadedBy->value, $part->status]);
            }
        }
        self::assertSame([], $store->splitGroup(new TenantId('beta'), $acme->id));
        $earlier = array_map(static fn (Extraction $e): string => $e->id->value, $store->splitGroup(new TenantId('acme'), $acme->id));
        self::assertSame($earlier, array_map(static fn (Extraction $e): ?string => $e->duplicateOf?->value, $store->splitGroup(new TenantId('acme'), $again->id)));
        self::assertNull($store->splitGroup(new TenantId('beta'), $beta->id)[1]->duplicateOf, 'never a duplicate of another tenant');

        $list = (string) $this->request('bob', 'beta', '/api/document-extract/v1/documents')->getContent();
        self::assertSame(3, substr_count($list, '"id"'));
        self::assertStringNotContainsString($acme->id->value, $list);
    }

    #[Test]
    public function memoryStaysFlatOverManyRequests(): void
    {
        // Production-like (no debug): the debug kernel keeps every request's logs and traces by design.
        $this->boot(['ui' => ['enabled' => true], 'tenant' => ['resolver' => 'test.tenant_resolver']], ['ui' => true, 'no_debug' => true]);
        $this->seed(1, tenant: 'acme');
        for ($i = 0; $i < 20; ++$i) {
            $this->request('alice', 'acme', '/document-extract/' . self::docId(1)->value);
        }
        gc_collect_cycles();
        $before = memory_get_usage();
        for ($i = 0; $i < 100; ++$i) {
            self::assertSame(200, $this->request($i % 2 === 0 ? 'alice' : 'bob', 'acme', '/document-extract/' . self::docId(1)->value)->getStatusCode());
        }
        gc_collect_cycles();

        self::assertLessThan(512 * 1024, memory_get_usage() - $before);
    }

    /**
     * @param array<string, string> $server extra server variables
     */
    private function request(?string $user, ?string $tenant, string $path, array $server = []): Response
    {
        self::assertNotNull($this->kernel);
        if ($user !== null) {
            $server += ['PHP_AUTH_USER' => $user, 'PHP_AUTH_PW' => 'x'];
        }
        if ($tenant !== null) {
            $server['HTTP_X_TENANT'] = $tenant;
        }
        $request  = Request::create($path, 'GET', server: $server);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }
}
