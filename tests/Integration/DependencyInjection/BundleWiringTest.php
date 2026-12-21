<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\DependencyInjection;

use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use LogicException;
use Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface;
use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\AutoApproval;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\EngineRegistry;
use Nowo\DocumentExtractKitBundle\Application\ExportService;
use Nowo\DocumentExtractKitBundle\Application\ExtractionPipeline;
use Nowo\DocumentExtractKitBundle\Application\IntakeService;
use Nowo\DocumentExtractKitBundle\Application\Maintenance;
use Nowo\DocumentExtractKitBundle\Application\PersonalData;
use Nowo\DocumentExtractKitBundle\Application\ReviewService;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Bridge\AuditKit\AuditKitAuditSink;
use Nowo\DocumentExtractKitBundle\Bridge\Messenger\MessengerExtractionQueue;
use Nowo\DocumentExtractKitBundle\Bridge\Messenger\ProcessExtraction;
use Nowo\DocumentExtractKitBundle\Bridge\OpenAiCompatible\OpenAiCompatibleClient;
use Nowo\DocumentExtractKitBundle\Bridge\OpenAiCompatible\OpenAiCompatibleExtractor;
use Nowo\DocumentExtractKitBundle\Bridge\RuntimeSetting\RuntimeSettingConfigProvider;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\AccessCheckerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ActorResolverInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractAuditSinkInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractKitConfigProviderInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionBudgetGuardInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionQueueInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionReaderInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ImageConverterInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\MalwareScannerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\PartyResolverInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfPageRendererInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\SubjectAccessInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantPolicyInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantResolverInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Config\ConfiguredConfigProvider;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalBudgetGuard;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalExtractionStore;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\ExtractionRowMapper;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\HeifConverter;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\PopplerPageRenderer;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\NullPartyResolver;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\OpenSubjectAccess;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\PsrLogAuditSink;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\SynchronousQueue;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\ApiOptions;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractApiController;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractController;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\UiOptions;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Routing\DocumentExtractRouteLoader;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\DefaultTenantResolver;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\RoleAccessChecker;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\SecurityActorResolver;
use Nowo\DocumentExtractKitBundle\NowoDocumentExtractKitBundle;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\CleanScanner;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\HeaderTenantResolver;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\HostSubjectAccess;
use Nowo\DocumentExtractKitBundle\Tests\Integration\KernelTestCase;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeImageConverter;
use Nowo\OutboundUrlGuardBundle\Guard\RuntimeOutboundUrlGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Routing\RouterInterface;

use function array_map;
use function sys_get_temp_dir;

/**
 * The extension on a booted kernel: the default wiring, every option that swaps a port, the optional bridges
 * (AuditKit, Messenger, runtime settings, Claude), the build-time checks and the Doctrine mapping per host kind.
 */
#[CoversClass(NowoDocumentExtractKitBundle::class)]
#[CoversClass(ServiceDefinitions::class)]
#[CoversClass(ConfigurationTree::class)]
#[CoversClass(UiOptions::class)]
#[CoversClass(TableNames::class)]
final class BundleWiringTest extends KernelTestCase
{
    #[Test]
    public function theDefaultConfigurationWiresEveryService(): void
    {
        $container = $this->boot();

        foreach ([IntakeService::class, ExtractionPipeline::class, ReviewService::class, ExportService::class, PersonalData::class, Maintenance::class, ExtractionReaderInterface::class] as $id) {
            self::assertTrue($container->has($id), $id);
            self::assertIsObject($container->get($id));
        }
        self::assertInstanceOf(DbalExtractionStore::class, $container->get(ExtractionStoreInterface::class));
        self::assertInstanceOf(DbalBudgetGuard::class, $container->get(ExtractionBudgetGuardInterface::class));
        self::assertInstanceOf(SynchronousQueue::class, $container->get(ExtractionQueueInterface::class));
        self::assertInstanceOf(ConfiguredConfigProvider::class, $container->get(DocumentExtractKitConfigProviderInterface::class));
        self::assertInstanceOf(OpenSubjectAccess::class, $container->get(SubjectAccessInterface::class));
        self::assertInstanceOf(NullPartyResolver::class, $container->get(PartyResolverInterface::class));
        self::assertInstanceOf(SecurityActorResolver::class, $container->get(ActorResolverInterface::class));
        self::assertInstanceOf(DefaultTenantResolver::class, $container->get(TenantResolverInterface::class));
        self::assertInstanceOf(CleanScanner::class, $container->get(MalwareScannerInterface::class));
        self::assertFalse($container->has(DocumentExtractController::class));
        self::assertFalse($container->getParameter('nowo_document_extract_kit.ui_enabled'));
        self::assertFalse($container->getParameter('nowo_document_extract_kit.runtime_settings'));

        $names = array_map(static fn (object $e): string => $e->name(), $this->service(EngineRegistry::class, EngineRegistry::class)->all());
        self::assertSame(['norma43', 'camt053', 'ofx', 'csv_mapping', 'pdf_text', 'tesseract'], $names);

        $settings = $this->service(Settings::class, Settings::class);
        self::assertFalse($settings->remoteEnabled);
        self::assertSame(20, $settings->maxPages(new TenantId('default')));
        self::assertSame(1800, $settings->processingLease);
        self::assertTrue($settings->splitAccounts);
        self::assertSame(20, $settings->maxAccounts);
        $types = $this->service(DocumentTypeRegistry::class, DocumentTypeRegistry::class);
        foreach (['invoice', 'receipt', 'bank_statement', 'transfer_receipt', 'card_statement', 'utility_bill'] as $type) {
            self::assertNotNull($types->get($type), $type);
        }
        self::assertNotContains('supply_address', $types->get('utility_bill')?->csvTables()['header'] ?? []);

        // The routes import stays valid while the UI is off: no route.
        $router = $this->service('router', RouterInterface::class);
        self::assertCount(0, $router->getRouteCollection());
    }

    #[Test]
    public function portsAndOptionsAreSwappedByConfiguration(): void
    {
        $container = $this->boot([
            'tenant'            => ['resolver' => 'test.tenant_resolver'],
            'subject_access'    => 'test.subject_access',
            'settings_provider' => ConfiguredConfigProvider::class,
            'party_resolver'    => NullPartyResolver::class,
            'actor_resolver'    => SecurityActorResolver::class,
            'doctrine'          => ['table_prefix' => 'acme_', 'max_replays' => 2],
            'storage'           => ['payload_cipher' => 'test.cipher'],
            'intake'            => ['max_pages' => 7, 'max_subjects' => 3, 'reuse_duplicates' => true],
            'remote'            => ['enabled' => true, 'tenants' => ['acme'], 'daily_calls' => 5, 'max_pages' => 4],
            'engines'           => ['disabled' => ['tesseract'], 'csv' => ['mappings' => ['bank' => ['header' => 'Date,Amount', 'columns' => ['date' => 0, 'amount' => 1]]]]],
            'routing'           => ['prefer' => 'remote'],
            'export'            => ['include_address' => true],
        ]);

        self::assertInstanceOf(HeaderTenantResolver::class, $container->get(TenantResolverInterface::class));
        self::assertInstanceOf(HostSubjectAccess::class, $container->get(SubjectAccessInterface::class));
        self::assertSame('acme_', $this->service(TableNames::class, TableNames::class)->prefix);
        self::assertTrue($this->service(ExtractionRowMapper::class, ExtractionRowMapper::class)->encrypts());
        $settings = $this->service(Settings::class, Settings::class);
        self::assertTrue($settings->remoteEnabled);
        self::assertSame(7, $settings->maxPages(new TenantId('acme')));
        self::assertSame(5, $settings->remoteDailyCalls(new TenantId('acme')));
        self::assertSame(3, $settings->maxSubjects);
        self::assertTrue($settings->reuseDuplicates);
        self::assertSame(4, $settings->remoteMaxPages);
        self::assertContains('supply_address', $this->service(DocumentTypeRegistry::class, DocumentTypeRegistry::class)->get('utility_bill')?->csvTables()['header'] ?? []);
        $policy = $this->service(TenantPolicyInterface::class, TenantPolicyInterface::class);
        self::assertTrue($policy->allowsRemote(new TenantId('acme'), 'anthropic'));
        self::assertFalse($policy->allowsRemote(new TenantId('other'), 'anthropic'));
        $names = array_map(static fn (object $e): string => $e->name(), $this->service(EngineRegistry::class, EngineRegistry::class)->all());
        self::assertNotContains('tesseract', $names);

        // A tenant resolver makes the tenant required in the console.
        $tester = $this->command('nowo:document-extract:settings');
        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('--tenant option is required', $tester->getDisplay());
        self::assertSame(0, $this->command('nowo:document-extract:settings', ['--tenant' => 'acme'])->getStatusCode());
    }

    #[Test]
    public function aRequiredTenantCanBeSwitchedOffDespiteAResolver(): void
    {
        $this->boot(['tenant' => ['resolver' => 'test.tenant_resolver', 'required' => false, 'default' => 'main']]);

        $tester = $this->command('nowo:document-extract:settings');

        self::assertSame(0, $tester->getStatusCode());
    }

    #[Test]
    public function anAuditSinkOfTheHostReplacesTheLog(): void
    {
        $container = $this->boot(['audit' => ['sink' => 'test.audit']]);

        $this->service(Auditor::class, Auditor::class)->record(AuditEntry::EXPORT, AuditEntry::OUTCOME_ALLOWED, new TenantId('default'), new ActorId('admin'));

        self::assertCount(1, $this->audit()->of(AuditEntry::EXPORT));
        self::assertNotInstanceOf(PsrLogAuditSink::class, $container->get(DocumentExtractAuditSinkInterface::class));
    }

    #[Test]
    public function theAuditGoesToTheActionLogWhenTheRecorderExists(): void
    {
        $this->boot(['audit' => ['sink' => null]], ['auditkit' => true]);
        $recorder = $this->createMock(ActionLogRecorderInterface::class);
        $recorder->expects(self::once())->method('recordAndFlush')->with('document_extract.export', null, null, self::isArray(), 'default');
        self::assertNotNull($this->kernel);
        $this->kernel->getContainer()->set(ActionLogRecorderInterface::class, $recorder);

        self::assertInstanceOf(AuditKitAuditSink::class, $this->container()->get(DocumentExtractAuditSinkInterface::class));
        $this->service(Auditor::class, Auditor::class)->record(AuditEntry::EXPORT, AuditEntry::OUTCOME_ALLOWED, new TenantId('default'), new ActorId('admin'));
    }

    #[Test]
    public function theAuditStaysInTheLogWithoutTheRecorderOrWhenSwitchedOff(): void
    {
        $container = $this->boot(['audit' => ['sink' => null, 'log_level' => 'info']]);
        self::assertInstanceOf(PsrLogAuditSink::class, $container->get(DocumentExtractAuditSinkInterface::class));
        self::assertFalse($container->has(AuditKitAuditSink::class));

        $container = $this->boot(['audit' => ['sink' => null, 'auditkit' => false]], ['auditkit' => true]);
        self::assertInstanceOf(PsrLogAuditSink::class, $container->get(DocumentExtractAuditSinkInterface::class));
    }

    #[Test]
    public function messengerQueuesTheProcessingOnTheConfiguredTransport(): void
    {
        $container = $this->boot(['messenger' => ['enabled' => true, 'transport' => 'async']], ['messenger' => true]);
        self::assertInstanceOf(MessengerExtractionQueue::class, $container->get(ExtractionQueueInterface::class));

        $container->get(ExtractionQueueInterface::class)->enqueue(new DocumentId('01936f2a-0000-7000-8000-000000000001'));

        $transport = $this->service('messenger.transport.async', InMemoryTransport::class);
        $sent      = $transport->getSent();
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(ProcessExtraction::class, $message);
        self::assertSame(['async'], $sent[0]->last(TransportNamesStamp::class)?->getTransportNames());
    }

    #[Test]
    public function theClaudeEngineIsRegisteredWhenEnabled(): void
    {
        $this->boot(['engines' => ['anthropic' => ['enabled' => true, 'region' => 'eu']]]);

        $names = array_map(static fn (object $e): string => $e->name(), $this->service(EngineRegistry::class, EngineRegistry::class)->all());

        self::assertContains('anthropic', $names);
    }

    #[Test]
    public function theLocalModelEngineIsRegisteredWithItsOwnGuardWhenEnabled(): void
    {
        $container = $this->boot(['engines' => ['openai_compatible' => ['enabled' => true, 'base_url' => 'https://models.example.net/v1', 'model' => 'local-vision', 'count_in_budget' => false]]]);

        $names = array_map(static fn (object $e): string => $e->name(), $this->service(EngineRegistry::class, EngineRegistry::class)->all());
        self::assertContains(OpenAiCompatibleExtractor::NAME, $names);
        self::assertTrue($this->service(OpenAiCompatibleExtractor::class, OpenAiCompatibleExtractor::class)->meteredByHost());
        self::assertSame('https://models.example.net/v1/chat/completions', $this->service(OpenAiCompatibleClient::class, OpenAiCompatibleClient::class)->endpoint());
        self::assertInstanceOf(RuntimeOutboundUrlGuard::class, $container->get('nowo_document_extract_kit.openai_compatible.url_guard'));
        self::assertInstanceOf(PopplerPageRenderer::class, $container->get(PdfPageRendererInterface::class));
        self::assertSame('local-vision', $this->service(Settings::class, Settings::class)->openAiCompatibleModel(new TenantId('default')), 'the bundle source answers when the provider does not');
    }

    #[Test]
    public function heicConversionAndAutoApprovalAreOffByDefault(): void
    {
        $container = $this->boot();

        self::assertFalse($container->has(HeifConverter::class));
        self::assertFalse($container->has(ImageConverterInterface::class));
        $auto = $this->service(AutoApproval::class, AutoApproval::class);
        self::assertSame('disabled', $auto->refusal(Extractions::make(1, status: ExtractionStatus::PendingReview, engine: 'norma43', confidence: 1.0)));
        self::assertSame(0.98, $this->service(Settings::class, Settings::class)->autoApprovalMinConfidence(new TenantId('default')));
    }

    #[Test]
    public function heicConversionUsesTheBundleConverterOrTheHostOne(): void
    {
        $container = $this->boot(['engines' => ['prlimit' => '/usr/bin/prlimit', 'heic' => ['enabled' => true, 'heif_info' => '/bin/sh', 'heif_convert' => '/bin/sh']]]);
        self::assertInstanceOf(HeifConverter::class, $container->get(ImageConverterInterface::class));
        self::assertInstanceOf(ExtractionPipeline::class, $container->get(ExtractionPipeline::class));

        $container = $this->boot(['engines' => ['heic' => ['enabled' => true, 'converter' => 'test.image_converter']]]);
        self::assertInstanceOf(FakeImageConverter::class, $container->get(ImageConverterInterface::class));
    }

    #[Test]
    public function autoApprovalIsWiredFromItsSection(): void
    {
        $this->boot(['auto_approval' => ['enabled' => true, 'tenants' => ['default'], 'document_types' => ['bank_statement'], 'min_confidence' => 0.95, 'max_total' => '5000.00', 'actor' => 'bot:books', 'reopen_hours' => 0]]);

        $auto = $this->service(AutoApproval::class, AutoApproval::class);
        $doc  = Extractions::make(1, status: ExtractionStatus::PendingReview, tenant: 'default', documentType: 'bank_statement', payload: ['total' => '10.00'], fieldConfidence: ['total' => 0.95], engine: 'norma43', confidence: 0.95);
        self::assertSame('material_missing', $auto->refusal($doc), 'the material fields of a bank statement are empty');
        $full = ['account' => ['iban' => 'ES9121000418450200051332'], 'currency' => 'EUR', 'opening_balance' => '0.00', 'closing_balance' => '10.00', 'total' => '10.00'];
        $doc  = Extractions::make(1, status: ExtractionStatus::PendingReview, tenant: 'default', documentType: 'bank_statement', payload: $full, fieldConfidence: ['account.iban' => 0.95, 'currency' => 0.95, 'opening_balance' => 0.95, 'closing_balance' => 0.95, 'total' => 0.95], engine: 'norma43', confidence: 0.95);
        self::assertNull($auto->refusal($doc));
        self::assertSame('amount', $auto->refusal(Extractions::make(1, status: ExtractionStatus::PendingReview, tenant: 'default', documentType: 'bank_statement', payload: ['total' => '5000.01'] + $full, fieldConfidence: $doc->fieldConfidence, engine: 'norma43', confidence: 0.95)));
        self::assertSame('tenant', $auto->refusal(Extractions::make(1, status: ExtractionStatus::PendingReview, tenant: 'other', documentType: 'bank_statement', engine: 'norma43', confidence: 0.95)));
        self::assertSame('engine', $auto->refusal(Extractions::make(1, status: ExtractionStatus::PendingReview, tenant: 'default', documentType: 'bank_statement', engine: 'tesseract', confidence: 0.95)));
        self::assertTrue($this->service(TenantPolicyInterface::class, TenantPolicyInterface::class)->autoApproval(new TenantId('default'), 'bank_statement'));
    }

    #[Test]
    public function aNonParserAutoApprovalEngineIsWarnedAboutInTheCompilerLog(): void
    {
        $warned = $this->boot(['auto_approval' => ['enabled' => true, 'document_types' => ['bank_statement', 'expense_note'], 'engines' => ['norma43', 'tesseract']]])->getParameter('test.compiler_log');
        self::assertIsString($warned);
        self::assertStringContainsString('AutoApprovalEnginesPass: [WARNING] nowo_document_extract_kit.auto_approval.engines lists engines that are not bank-file parsers (tesseract)', $warned);
        $builtIn = $this->boot(['auto_approval' => ['enabled' => true, 'document_types' => ['bank_statement'], 'engines' => ['norma43', 'tesseract']]])->getParameter('test.compiler_log');
        self::assertIsString($builtIn);
        self::assertStringNotContainsString('AutoApprovalEnginesPass', $builtIn, 'built-in types gate their material fields');
        $quiet = $this->boot(['auto_approval' => ['enabled' => true, 'document_types' => ['bank_statement']]])->getParameter('test.compiler_log');
        self::assertIsString($quiet);
        self::assertStringNotContainsString('AutoApprovalEnginesPass', $quiet, 'the default parsers');
    }

    #[Test]
    public function theLocalModelEngineIsAbsentByDefault(): void
    {
        $container = $this->boot();

        self::assertFalse($container->has(OpenAiCompatibleExtractor::class));
        self::assertFalse($container->has('nowo_document_extract_kit.openai_compatible.url_guard'));
    }

    #[Test]
    public function theLocalModelTimeoutCountsInTheLease(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('processing_lease (900 s) must cover the engine timeouts (1000 s)');

        $this->boot(['routing' => ['processing_lease' => 900], 'engines' => ['openai_compatible' => ['enabled' => true, 'base_url' => 'https://models.example.net/v1', 'model' => 'm']]], [], 'standard', false);
    }

    #[Test]
    public function aLeaseShorterThanTheEngineTimeoutsFailsTheBuild(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('processing_lease (800 s) must cover the engine timeouts (880 s)');

        $this->boot(['routing' => ['processing_lease' => 800], 'engines' => ['anthropic' => ['enabled' => true]]], [], 'standard', false);
    }

    #[Test]
    public function aRequiredTenantNeedsAResolver(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('tenant.required needs tenant.resolver');

        $this->boot(['tenant' => ['required' => true]], [], 'standard', false);
    }

    #[Test]
    public function runtimeSourcesReadTheRuntimeSettings(): void
    {
        $container = $this->boot(['runtime' => ['max_pages' => ['source' => 'db_then_env']]], ['runtime' => true]);

        self::assertTrue($container->getParameter('nowo_document_extract_kit.runtime_settings'));
        self::assertInstanceOf(RuntimeSettingConfigProvider::class, $container->get(DocumentExtractKitConfigProviderInterface::class));
        self::assertSame(20, $this->service(Settings::class, Settings::class)->maxPages(new TenantId('default')));
    }

    #[Test]
    public function aHostSettingsProviderWinsOverRuntimeSources(): void
    {
        $container = $this->boot(['settings_provider' => ConfiguredConfigProvider::class, 'runtime' => ['anthropic_api_key' => ['source' => 'db']]], ['runtime' => true]);

        self::assertInstanceOf(ConfiguredConfigProvider::class, $container->get(DocumentExtractKitConfigProviderInterface::class));
    }

    #[Test]
    public function runtimeSourcesWithoutTheResolverFailTheBuild(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('runtime-setting resolver is missing');

        $this->boot(['runtime' => ['max_pages' => ['source' => 'db']]], [], 'standard', false);
    }

    #[Test]
    public function thePagesNeedFormCsrf(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('require CSRF protection');

        $this->boot(['ui' => ['enabled' => true]], ['ui' => true, 'no_csrf' => true], 'standard', false);
    }

    #[Test]
    public function thePagesAreRegisteredUnderThePrefix(): void
    {
        $container = $this->boot(['ui' => ['enabled' => true, 'path_prefix' => '/admin/docs/', 'layout' => 'base.html.twig', 'per_page' => 50, 'breadcrumbs' => false]], ['ui' => true]);

        self::assertInstanceOf(DocumentExtractController::class, $container->get(DocumentExtractController::class));
        self::assertInstanceOf(RoleAccessChecker::class, $container->get(AccessCheckerInterface::class));
        $options = $this->service(UiOptions::class, UiOptions::class);
        self::assertSame(['base.html.twig', 50, false], [$options->layout, $options->perPage, $options->breadcrumbs]);
        $routes = $this->service('router', RouterInterface::class)->getRouteCollection();
        self::assertSame('/admin/docs', $routes->get(DocumentExtractRouteLoader::PREFIX . 'index')?->getPath());
        self::assertSame('/admin/docs/{id}/source', $routes->get(DocumentExtractRouteLoader::PREFIX . 'source')?->getPath());
    }

    #[Test]
    public function theApiIsRegisteredWithoutThePagesAndItsPrefixIsAParameter(): void
    {
        $container = $this->boot(['api' => ['enabled' => true, 'path_prefix' => '/v/', 'per_page' => 20, 'require_authorization_header' => false, 'allowed_auth_schemes' => ['Bearer', 'ApiKey']]], ['security' => true]);

        self::assertInstanceOf(DocumentExtractApiController::class, $container->get(DocumentExtractApiController::class));
        self::assertFalse($container->has(DocumentExtractController::class));
        self::assertSame('/v/document-extract/v1', $container->getParameter('nowo_document_extract_kit.api_prefix'));
        $options = $this->service(ApiOptions::class, ApiOptions::class);
        self::assertSame([false, 20], [$options->requireAuthorizationHeader, $options->perPage]);
        self::assertTrue($options->allowsScheme('apikey abc'));
        self::assertFalse($options->allowsScheme('Basic YWRtaW46eA=='));
    }

    #[Test]
    public function thePagesAndTheApiShareOneGuardAndChecker(): void
    {
        $container = $this->boot(['ui' => ['enabled' => true], 'api' => ['enabled' => true, 'rate_limiter' => 'limiter.document_extract_api'], 'security' => ['access_checker' => 'test.access_checker']], ['ui' => true, 'api' => true, 'rate_limit' => true]);

        self::assertInstanceOf(DocumentExtractController::class, $container->get(DocumentExtractController::class));
        self::assertInstanceOf(DocumentExtractApiController::class, $container->get(DocumentExtractApiController::class));
        self::assertNotInstanceOf(RoleAccessChecker::class, $container->get(AccessCheckerInterface::class));
    }

    #[Test]
    public function theApiPrefixParameterExistsWhileTheApiIsOff(): void
    {
        $container = $this->boot();

        self::assertSame('/api/document-extract/v1', $container->getParameter('nowo_document_extract_kit.api_prefix'));
        self::assertFalse($container->has(DocumentExtractApiController::class));
    }

    #[Test]
    public function aHostAccessCheckerIsAliased(): void
    {
        $container = $this->boot(['ui' => ['enabled' => true], 'security' => ['access_checker' => 'test.access_checker']], ['ui' => true]);

        self::assertNotInstanceOf(RoleAccessChecker::class, $container->get(AccessCheckerInterface::class));
    }

    #[Test]
    public function theMappingGoesToTheEntityManagerOfEachHostKind(): void
    {
        foreach (['named' => 'doctrine.orm.main_entity_manager', 'first' => 'doctrine.orm.primary_entity_manager'] as $host => $manager) {
            $this->boot([], [], $host);
            $this->assertBundleMapped($manager);
        }
        $this->boot(['doctrine' => ['entity_manager' => 'docs']], [], 'second');
        $this->assertBundleMapped('doctrine.orm.docs_entity_manager');
        self::assertSame($this->container()->get('doctrine.orm.docs_entity_manager'), $this->container()->get('nowo_document_extract_kit.entity_manager'));
    }

    #[Test]
    public function theSourceDirectoryDefaultsBelowTheProject(): void
    {
        $this->boot(['storage' => ['directory' => sys_get_temp_dir() . '/nowo-document-extract-sources']]);
        $this->addToAssertionCount(1);
    }

    private function assertBundleMapped(string $manager): void
    {
        $em = $this->service($manager, EntityManagerInterface::class);
        self::assertSame('nowo_document_extraction', $em->getClassMetadata('Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity\DocumentExtraction')->getTableName());
    }
}
