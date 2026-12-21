<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection;

use Anthropic\Client as AnthropicClient;
use Http\Discovery\Psr17FactoryDiscovery;
use Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface;
use Nowo\DocumentExtractKitBundle\Application\ApiDocumentPresenter;
use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\AutoApproval;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\EngineRegistry;
use Nowo\DocumentExtractKitBundle\Application\ExportService;
use Nowo\DocumentExtractKitBundle\Application\ExtractionPipeline;
use Nowo\DocumentExtractKitBundle\Application\ExtractionQueries;
use Nowo\DocumentExtractKitBundle\Application\ExtractionReader;
use Nowo\DocumentExtractKitBundle\Application\IntakeService;
use Nowo\DocumentExtractKitBundle\Application\Maintenance;
use Nowo\DocumentExtractKitBundle\Application\PartyMatcher;
use Nowo\DocumentExtractKitBundle\Application\PersonalData;
use Nowo\DocumentExtractKitBundle\Application\ReviewService;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Application\ThreeWayMatcher;
use Nowo\DocumentExtractKitBundle\Bridge\Anthropic\AnthropicClientFactory;
use Nowo\DocumentExtractKitBundle\Bridge\Anthropic\AnthropicExtractor;
use Nowo\DocumentExtractKitBundle\Bridge\Anthropic\AnthropicTransport;
use Nowo\DocumentExtractKitBundle\Bridge\AuditKit\AuditKitAuditSink;
use Nowo\DocumentExtractKitBundle\Bridge\Http\RemoteCall;
use Nowo\DocumentExtractKitBundle\Bridge\Messenger\MessengerExtractionQueue;
use Nowo\DocumentExtractKitBundle\Bridge\Messenger\ProcessExtraction;
use Nowo\DocumentExtractKitBundle\Bridge\Messenger\ProcessExtractionHandler;
use Nowo\DocumentExtractKitBundle\Bridge\OpenAiCompatible\OpenAiCompatibleClient;
use Nowo\DocumentExtractKitBundle\Bridge\OpenAiCompatible\OpenAiCompatibleExtractor;
use Nowo\DocumentExtractKitBundle\Bridge\RuntimeSetting\RuntimeSettingConfigProvider;
use Nowo\DocumentExtractKitBundle\Domain\Document\PartyKeys;
use Nowo\DocumentExtractKitBundle\Domain\Port\AccessCheckerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ActorResolverInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractAuditSinkInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractKitConfigProviderInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExportFormatterInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionBudgetGuardInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionQueueInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionReaderInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\IdGeneratorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ImageConverterInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\MalwareScannerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\PartyResolverInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfInspectorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfPageCopierInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfPageRendererInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ScratchFilesInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\SourceFileStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\SubjectAccessInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantPolicyInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantResolverInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ThreeWayMatchStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\CardStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\DeliveryNoteType;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\InvoiceType;
use Nowo\DocumentExtractKitBundle\Domain\Type\PurchaseOrderType;
use Nowo\DocumentExtractKitBundle\Domain\Type\ReceiptType;
use Nowo\DocumentExtractKitBundle\Domain\Type\TransferReceiptType;
use Nowo\DocumentExtractKitBundle\Domain\Type\UtilityBillType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Config\ConfiguredConfigProvider;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\ConnectionOnlyRegistry;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalBudgetGuard;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalCardMasker;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalExtractionStore;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalThreeWayMatchStore;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalWriteRunner;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\ExtractionRowMapper;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\SchemaMetadataListener;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\Camt053Parser;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\CsvMapping;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\CsvStatementParser;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\HeifConverter;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\Norma43Parser;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\OfxParser;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\PdfInfoInspector;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\PdfTextEngine;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\PopplerPageCopier;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\PopplerPageRenderer;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\TesseractEngine;
use Nowo\DocumentExtractKitBundle\Infrastructure\Export\CsvExportFormatter;
use Nowo\DocumentExtractKitBundle\Infrastructure\Export\JsonExportFormatter;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandRunnerInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\SymfonyCommandRunner;
use Nowo\DocumentExtractKitBundle\Infrastructure\Scanner\ClamdScanner;
use Nowo\DocumentExtractKitBundle\Infrastructure\Storage\FilesystemSourceStore;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\ConfiguredTenantPolicy;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\NullPartyResolver;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\OpenSubjectAccess;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\PsrLogAuditSink;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\SynchronousQueue;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\UuidV7IdGenerator;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\EnginesCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\ExportCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\IntakeCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\MaintenanceCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\MaskCardsCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\PersonalDataCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\ProcessCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\SettingsCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\ApiOptions;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractApiController;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractController;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\UiOptions;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\AuditSinkPass;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\CsrfProtectionPass;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\RuntimeSettingsPass;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\DecisionType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\ReviewType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\RowType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\UploadType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Routing\DocumentExtractRouteLoader;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\AllowAllAccessChecker;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\DefaultTenantResolver;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\DocumentExtractGuard;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\RoleAccessChecker;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\SecurityActorResolver;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\OutboundUrlGuardBundle\Dns\HostnameDnsLookup;
use Nowo\OutboundUrlGuardBundle\Guard\ConfiguredAllowPrivateResolver;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuardFactory;
use Nowo\OutboundUrlGuardBundle\Guard\RuntimeOutboundUrlGuard;
use Nowo\RuntimeSettingContract\Bridge\Symfony\DependencyInjection\RuntimeSettingsConfiguration;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingResolver;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingType;
use Nowo\RuntimeSettingContract\Contract\Validator\IntRange;
use Nowo\RuntimeSettingContract\Contract\Validator\SingleLineString;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnit;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitPolicy;
use Nowo\UiKitBundle\Dialog\RemoteDialogResponder;
use Nowo\UiKitBundle\View\ListPage;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Validator\Constraints\File;
use Twig\Environment;

use function class_exists;
use function interface_exists;
use function is_string;
use function rtrim;
use function sprintf;
use function sys_get_temp_dir;

/**
 * Registers the bundle's services from the processed configuration. Optional packages (Messenger, SecurityBundle,
 * UiKit, FormKit, the SDK, the HTTP client) are checked only when the option that needs them is on.
 *
 * @phpstan-type RuntimeEntry array{source: string, key: string, on_error: string, provider?: string|null}
 * @phpstan-type Engines array{
 *     work_dir: string|null,
 *     memory_limit: int,
 *     prlimit: string,
 *     disabled: list<string>,
 *     pdf_info: array{binary: string, timeout: float, idle_timeout: float},
 *     pdf_pages: array{pdfseparate: string, pdfunite: string, timeout: float, idle_timeout: float, max_bytes: int|null},
 *     pdf_text: array{binary: string, timeout: float, idle_timeout: float},
 *     tesseract: array{binary: string, pdftoppm: string, languages: string, timeout: float, idle_timeout: float, max_pages: int, dpi: int, max_megapixels: int},
 *     csv: array{mappings: array<string, array{header: string, delimiter: string, decimal: string, thousands: string, date_format: string, currency: string, iban: string|null, columns: array<string, string>}>},
 *     anthropic: array{enabled: bool, api_key: string|null, model: string, base_url: string|null, max_tokens: int, timeout: float, connect_timeout: float, region: string|null, retention: string|null},
 *     norma43: array{split_accounts: bool, max_accounts: int},
 *     heic: array{enabled: bool, heif_info: string, heif_convert: string, converter: string|null, timeout: float, cpu_seconds: int, memory_limit: int, max_bytes: int, min_libheif: string|null},
 *     openai_compatible: array{enabled: bool, base_url: string|null, allow_private: bool|string, allow_http: bool|string, api_key: string|null, model: string|null, structured_output: 'json_object'|'json_schema', count_in_budget: bool, max_pages: int, max_tokens: int, timeout: float, max_response_bytes: int, region: string|null, retention: string|null}
 * }
 * @phpstan-type Config array{
 *     tenant: array{default: string, resolver: string|null, required: bool|null},
 *     settings_provider: string|null,
 *     subject_access: string|null,
 *     actor_resolver: string|null,
 *     party_resolver: string|null,
 *     doctrine: array{entity_manager: string|null, table_prefix: string, max_replays: int},
 *     intake: array{max_bytes: int|string, max_pages: int|string, max_subjects: int, reuse_duplicates: bool},
 *     storage: array{directory: string, service: string|null, payload_cipher: string|null},
 *     party_keys: array{enabled: bool, secret: string|null, key_id: string, previous: array<string, string>},
 *     scanner: array{service: string|null, clamd: array{dsn: string|null, connect_timeout: float, read_timeout: int}},
 *     retention: array{days: int|string, pending_days: int|string, data_days: array{approved: int, rejected: int, failed: int}},
 *     routing: array{prefer: string, accept_confidence: float, max_attempts: int, retry_delay: int, processing_lease: int},
 *     export: array{csv_delimiter: string, csv_decimal: string, csv_bom: bool, max_documents: int, include_address: bool},
 *     messenger: array{enabled: bool, bus: string, transport: string|null},
 *     audit: array{auditkit: bool, sink: string|null, log_level: string},
 *     engines: Engines,
 *     remote: array{enabled: bool|string, tenants: list<string>, tenant_policy: string|null, budget_guard: string|null, daily_calls: int|string, daily_pages: int|string, max_pages: int},
 *     auto_approval: array{enabled: bool|string, tenants: list<string>, document_types: list<string>, engines: list<string>, min_confidence: float, max_total: string|null, actor: string, reopen_hours: int},
 *     three_way_match: array{enabled: bool, price_tolerance: string, quantity_tolerance: string, max_group: int, max_lines: int, key_secret: string|null},
 *     security: array{access_roles: list<string>, review_roles: list<string>, access_checker: string|null, allow_unauthenticated: bool},
 *     ui: array{enabled: bool, path_prefix: string, layout: string|null, per_page: int, breadcrumbs: bool},
 *     api: array{enabled: bool, path_prefix: string, require_authorization_header: bool, allowed_auth_schemes: list<string>, rate_limiter: string|null, per_page: int},
 *     runtime: array<string, RuntimeEntry>
 * }
 */
final class ServiceDefinitions
{
    /** Service and parameter prefix. */
    public const P = 'nowo_document_extract_kit.';

    /** Tag of extraction engines (built-in and host). */
    public const ENGINE_TAG = 'nowo_document_extract_kit.extractor';

    /** Tag of document types. */
    public const TYPE_TAG = 'nowo_document_extract_kit.document_type';

    /** Tag of export formatters. */
    public const FORMATTER_TAG = 'nowo_document_extract_kit.export_formatter';

    /** Runtime-setting types and validators: name => [type, validator arguments or null for a single-line string]. */
    private const RUNTIME_TYPES = [
        'remote_daily_calls'        => [RuntimeSettingType::Int, [0, 100000]],
        'remote_daily_pages'        => [RuntimeSettingType::Int, [0, 1000000]],
        'max_pages'                 => [RuntimeSettingType::Int, [1, 500]],
        'max_bytes'                 => [RuntimeSettingType::Int, [1024, 104857600]],
        'retention_days'            => [RuntimeSettingType::Int, [1, 3650]],
        'pending_retention_days'    => [RuntimeSettingType::Int, [1, 3650]],
        'anthropic_model'           => [RuntimeSettingType::String, null],
        'anthropic_api_key'         => [RuntimeSettingType::String, null],
        'openai_compatible_model'   => [RuntimeSettingType::String, null],
        'openai_compatible_api_key' => [RuntimeSettingType::String, null],
    ];

    /** Largest value of each string runtime setting, in bytes; the secret ones. */
    private const RUNTIME_STRINGS = [
        'anthropic_model'           => [64, false],
        'anthropic_api_key'         => [512, true],
        'openai_compatible_model'   => [128, false],
        'openai_compatible_api_key' => [512, true],
    ];

    /**
     * Registers the services.
     *
     * @param Config $config the processed configuration
     *
     * @throws InvalidArgumentException when an option is on without its package
     */
    public static function register(ContainerBuilder $container, array $config): void
    {
        $logger = new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $events = new Reference('event_dispatcher');
        $clock  = new Reference('clock');

        $container->registerForAutoconfiguration(DocumentExtractorInterface::class)->addTag(self::ENGINE_TAG);
        $container->registerForAutoconfiguration(DocumentTypeInterface::class)->addTag(self::TYPE_TAG);
        $container->registerForAutoconfiguration(ExportFormatterInterface::class)->addTag(self::FORMATTER_TAG);

        $required = $config['tenant']['required'] ?? ($config['tenant']['resolver'] !== null);
        if ($required && $config['tenant']['resolver'] === null) {
            throw new InvalidArgumentException('nowo_document_extract_kit.tenant.required needs tenant.resolver: web requests must never fall back to tenant.default.');
        }
        $tenant = $required ? null : $config['tenant']['default'];
        self::checkLease($config);
        self::storage($container, $config, $logger, $clock);
        self::settings($container, $config);
        self::audit($container, $config['audit'], $logger);

        foreach ([InvoiceType::class, ReceiptType::class, BankStatementType::class, CardStatementType::class, PurchaseOrderType::class, DeliveryNoteType::class] as $type) {
            $container->setDefinition($type, (new Definition($type))->addTag(self::TYPE_TAG));
        }
        $container->setDefinition(TransferReceiptType::class, (new Definition(TransferReceiptType::class, [$clock]))->addTag(self::TYPE_TAG));
        $container->setDefinition(UtilityBillType::class, (new Definition(UtilityBillType::class, [$config['export']['include_address']]))->addTag(self::TYPE_TAG));
        $container->setDefinition(DocumentTypeRegistry::class, new Definition(DocumentTypeRegistry::class, [new TaggedIteratorArgument(self::TYPE_TAG)]));
        self::engines($container, $config['engines'], $logger, $config['routing']['processing_lease']);
        $container->setDefinition(EngineRegistry::class, (new Definition(EngineRegistry::class, [new TaggedIteratorArgument(self::ENGINE_TAG), $config['routing']['prefer'], $config['engines']['disabled']]))->setPublic(true));

        $container->setDefinition(JsonExportFormatter::class, (new Definition(JsonExportFormatter::class))->addTag(self::FORMATTER_TAG));
        $export = $config['export'];
        $container->setDefinition(CsvExportFormatter::class, (new Definition(CsvExportFormatter::class))->addTag(self::FORMATTER_TAG));

        self::ports($container, $config, $logger, $clock);
        $queue = self::queue($container, $config['messenger']);

        $audit = new Reference(Auditor::class);
        $ids   = new Reference(IdGeneratorInterface::class);
        $container->setDefinition(PartyMatcher::class, new Definition(PartyMatcher::class, [new Reference(PartyResolverInterface::class), $logger]));
        $container->setDefinition(IntakeService::class, (new Definition(IntakeService::class, [
            new Reference(ExtractionStoreInterface::class),
            new Reference(SourceFileStoreInterface::class),
            new Reference(MalwareScannerInterface::class),
            new Reference(DocumentTypeRegistry::class),
            new Reference(Settings::class),
            new Reference(SubjectAccessInterface::class),
            $ids,
            new Reference(WriteRunnerInterface::class),
            $queue,
            $audit,
            $clock,
            new Reference(PdfInspectorInterface::class),
            $logger,
            $config['engines']['heic']['enabled'],
        ]))->setPublic(true)->addTag('monolog.logger', ['channel' => 'document_extract']));
        $auto = $config['auto_approval'];
        $container->setDefinition(AutoApproval::class, (new Definition(AutoApproval::class, [
            new Reference(TenantPolicyInterface::class),
            new Reference(Settings::class),
            new Reference(ExtractionStoreInterface::class),
            $ids,
            $events,
            $audit,
            $clock,
            $auto['enabled'],
            $auto['document_types'],
            $auto['engines'],
            $auto['max_total'],
            $auto['actor'],
            $auto['reopen_hours'],
            $logger,
            new Reference(DocumentTypeRegistry::class),
        ]))->addTag('monolog.logger', ['channel' => 'document_extract']));
        $match = $config['three_way_match'];
        $container->setDefinition(ThreeWayMatcher::class, (new Definition(ThreeWayMatcher::class, [
            new Reference(ExtractionStoreInterface::class),
            new Reference(ThreeWayMatchStoreInterface::class),
            new Reference(WriteRunnerInterface::class),
            $audit,
            $clock,
            $match['enabled'],
            $match['price_tolerance'],
            $match['quantity_tolerance'],
            $match['max_group'],
            $logger,
            $match['enabled'] ? $match['key_secret'] : null,
            $match['max_lines'],
        ]))->setPublic(true)->addTag('monolog.logger', ['channel' => 'document_extract']));
        $container->setDefinition(ExtractionPipeline::class, (new Definition(ExtractionPipeline::class, [
            new Reference(ExtractionStoreInterface::class),
            new Reference(SourceFileStoreInterface::class),
            new Reference(ScratchFilesInterface::class),
            new Reference(DocumentTypeRegistry::class),
            new Reference(EngineRegistry::class),
            new Reference(Settings::class),
            new Reference(TenantPolicyInterface::class),
            new Reference(ExtractionBudgetGuardInterface::class),
            new Reference(PartyMatcher::class),
            $ids,
            new Reference(WriteRunnerInterface::class),
            $queue,
            $events,
            $audit,
            $clock,
            $logger,
            new Reference(PdfPageCopierInterface::class),
            new Reference(AutoApproval::class),
            $config['engines']['heic']['enabled'] ? new Reference(ImageConverterInterface::class) : null,
            $config['engines']['tesseract']['max_megapixels'],
            new Reference(ThreeWayMatcher::class),
        ]))->setPublic(true)->addTag('monolog.logger', ['channel' => 'document_extract']));
        $container->setDefinition(ReviewService::class, (new Definition(ReviewService::class, [
            new Reference(ExtractionStoreInterface::class),
            new Reference(DocumentTypeRegistry::class),
            new Reference(PartyMatcher::class),
            new Reference(Settings::class),
            new Reference(SubjectAccessInterface::class),
            $ids,
            new Reference(WriteRunnerInterface::class),
            $events,
            $audit,
            $clock,
            new Reference(ThreeWayMatcher::class),
        ]))->setPublic(true));
        $container->setDefinition(ExportService::class, (new Definition(ExportService::class, [
            new Reference(ExtractionStoreInterface::class),
            new Reference(DocumentTypeRegistry::class),
            new Reference(Settings::class),
            new TaggedIteratorArgument(self::FORMATTER_TAG),
            $export['max_documents'],
            $export['csv_bom'],
        ]))->setPublic(true));
        $container->setDefinition(PersonalData::class, (new Definition(PersonalData::class, [
            new Reference(ExtractionStoreInterface::class),
            new Reference(SourceFileStoreInterface::class),
            $ids,
            new Reference(WriteRunnerInterface::class),
            $events,
            $audit,
            $clock,
            new Reference(PartyKeys::class),
            $logger,
        ]))->setPublic(true)->addTag('monolog.logger', ['channel' => 'document_extract']));
        $container->setDefinition(ExtractionReader::class, new Definition(ExtractionReader::class, [new Reference(ExtractionStoreInterface::class), new Reference(DocumentTypeRegistry::class)]));
        $container->setAlias(ExtractionReaderInterface::class, ExtractionReader::class)->setPublic(true);
        $container->setDefinition(Maintenance::class, (new Definition(Maintenance::class, [
            new Reference(ExtractionStoreInterface::class),
            new Reference(SourceFileStoreInterface::class),
            new Reference(Settings::class),
            new Reference(WriteRunnerInterface::class),
            $queue,
            $clock,
            $logger,
        ]))->setPublic(true)->addTag('monolog.logger', ['channel' => 'document_extract']));
        $container->setDefinition(ExtractionQueries::class, (new Definition(ExtractionQueries::class, [
            new Reference(ExtractionStoreInterface::class),
            new Reference(SourceFileStoreInterface::class),
            new Reference(DocumentTypeRegistry::class),
        ]))->setPublic(true));

        self::commands($container, $tenant, $config['engines']);
        self::ui($container, $config);
        self::api($container, $config, $clock);
    }

    /**
     * Connection, tables, store, write unit and the mapping listener.
     *
     * @param Config $config
     */
    private static function storage(ContainerBuilder $container, array $config, Reference $logger, Reference $clock): void
    {
        $doctrine = $config['doctrine'];
        $p        = self::P;
        $manager  = $doctrine['entity_manager'];
        $container->setAlias($p . 'entity_manager', is_string($manager) && $manager !== '' ? sprintf('doctrine.orm.%s_entity_manager', $manager) : 'doctrine.orm.entity_manager');
        $container->setDefinition($p . 'connection', (new Definition('Doctrine\DBAL\Connection'))->setFactory([new Reference($p . 'entity_manager'), 'getConnection']));
        $container->setDefinition(TableNames::class, new Definition(TableNames::class, [$doctrine['table_prefix']]));
        $cipher = $config['storage']['payload_cipher'];
        $container->setDefinition(ExtractionRowMapper::class, new Definition(ExtractionRowMapper::class, [$cipher === null ? null : new Reference($cipher), new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE)]));
        $keys = $config['party_keys'];
        $container->setDefinition(PartyKeys::class, new Definition(PartyKeys::class, [$keys['enabled'] ? $keys['secret'] : null, $keys['key_id'], $keys['enabled'] ? $keys['previous'] : []]));
        $container->setDefinition(DbalExtractionStore::class, new Definition(DbalExtractionStore::class, [new Reference($p . 'connection'), new Reference(TableNames::class), new Reference(ExtractionRowMapper::class), new Reference(PartyKeys::class)]));
        $container->setAlias(ExtractionStoreInterface::class, DbalExtractionStore::class)->setPublic(true);
        $container->setDefinition(DbalThreeWayMatchStore::class, new Definition(DbalThreeWayMatchStore::class, [new Reference($p . 'connection'), new Reference(TableNames::class)]));
        $container->setAlias(ThreeWayMatchStoreInterface::class, DbalThreeWayMatchStore::class);
        $container->setDefinition($p . 'write_unit', (new Definition(WriteUnit::class, [
            new Definition(ConnectionOnlyRegistry::class, [new Reference($p . 'connection')]),
            new Definition(WriteUnitPolicy::class, [$doctrine['max_replays']]),
            null,
            $clock,
            $logger,
            null,
            new Reference('nowo_transaction_doctrine.commit_ledger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->addTag('monolog.logger', ['channel' => 'document_extract']));
        $container->setDefinition(DbalWriteRunner::class, new Definition(DbalWriteRunner::class, [
            new Reference($p . 'write_unit'),
            (new Definition(DoctrineTransactionRunner::class))->setFactory([DoctrineTransactionRunner::class, 'forConnection'])->setArguments([new Reference($p . 'connection'), 1, $logger]),
        ]));
        $container->setAlias(WriteRunnerInterface::class, DbalWriteRunner::class);
        $container->setDefinition(DbalCardMasker::class, (new Definition(DbalCardMasker::class, [new Reference($p . 'connection'), new Reference(TableNames::class), new Reference(ExtractionRowMapper::class), new Reference(WriteRunnerInterface::class), $logger]))->addTag('monolog.logger', ['channel' => 'document_extract']));
        $container->setDefinition(SchemaMetadataListener::class, (new Definition(SchemaMetadataListener::class, [$doctrine['table_prefix']]))
            ->addTag('doctrine.event_listener', ['event' => 'loadClassMetadata']));
    }

    /**
     * The settings port (configured values, or runtime settings when a source other than env is chosen) and
     * {@see Settings}.
     *
     * @param Config $config
     */
    private static function settings(ContainerBuilder $container, array $config): void
    {
        $p          = self::P;
        $anthropic  = $config['engines']['anthropic'];
        $local      = $config['engines']['openai_compatible'];
        $configured = [
            'remote_daily_calls'     => $config['remote']['daily_calls'],
            'remote_daily_pages'     => $config['remote']['daily_pages'],
            'max_pages'              => $config['intake']['max_pages'],
            'max_bytes'              => $config['intake']['max_bytes'],
            'retention_days'         => $config['retention']['days'],
            'pending_retention_days' => $config['retention']['pending_days'],
            'anthropic_model'        => $anthropic['model'],
            'anthropic_api_key'      => $anthropic['api_key'],
        ];
        $container->setDefinition(ConfiguredConfigProvider::class, new Definition(ConfiguredConfigProvider::class, [
            ...array_values($configured),
            $config['retention']['data_days'],
            $config['routing']['accept_confidence'],
            $config['export']['csv_delimiter'] === 'tab' ? "\t" : $config['export']['csv_delimiter'],
            $config['export']['csv_decimal'],
            $local['model'],
            $local['api_key'],
        ]));
        $configured += ['openai_compatible_model' => $local['model'], 'openai_compatible_api_key' => $local['api_key']];

        $runtime     = $config['runtime'];
        $usesRuntime = false;
        $definitions = [];
        foreach (self::RUNTIME_TYPES as $name => [$type, $range]) {
            $validator         = $p . 'runtime.validator.' . $name;
            [$length, $secret] = self::RUNTIME_STRINGS[$name] ?? [64, false];
            $container->setDefinition($validator, $range === null ? new Definition(SingleLineString::class, [$length]) : new Definition(IntRange::class, $range));
            RuntimeSettingsConfiguration::registerDefinition($container, $p . 'runtime.' . $name, $runtime[$name], $type, $configured[$name], $secret, $validator, null, false, $secret ? $length : null);
            $definitions[$name] = new Reference($p . 'runtime.' . $name);
            $usesRuntime        = $usesRuntime || $runtime[$name]['source'] !== 'env';
        }
        $container->setParameter(RuntimeSettingsPass::PARAMETER, $usesRuntime);
        if ($usesRuntime) {
            $container->setDefinition(RuntimeSettingConfigProvider::class, new Definition(RuntimeSettingConfigProvider::class, [new Reference(RuntimeSettingResolver::class), $definitions, new Reference(ConfiguredConfigProvider::class)]));
        }
        $own = $usesRuntime ? RuntimeSettingConfigProvider::class : ConfiguredConfigProvider::class;
        $container->setAlias(DocumentExtractKitConfigProviderInterface::class, $config['settings_provider'] ?? $own)->setPublic(true);

        $container->setDefinition(Settings::class, (new Definition(Settings::class, [
            new Reference(DocumentExtractKitConfigProviderInterface::class),
            $config['remote']['enabled'],
            $config['routing']['max_attempts'],
            $config['routing']['retry_delay'],
            $config['remote']['max_pages'],
            $config['routing']['processing_lease'],
            $config['intake']['max_subjects'],
            $config['intake']['reuse_duplicates'],
            // The local vision model settings when the host's settings_provider does not answer them.
            new Reference($own),
            $config['engines']['norma43']['split_accounts'],
            $config['engines']['norma43']['max_accounts'],
            $config['auto_approval']['min_confidence'],
        ]))->setPublic(true));
    }

    /**
     * The built-in engines.
     *
     * @param Engines $engines
     * @param int $lease routing.processing_lease, seconds
     */
    private static function engines(ContainerBuilder $container, array $engines, Reference $logger, int $lease): void
    {
        $workDir = is_string($engines['work_dir']) && $engines['work_dir'] !== '' ? $engines['work_dir'] : null;
        // A private directory older than twice the processing lease belongs to a run that died: sweep() removes it.
        $container->setDefinition(TempFiles::class, new Definition(TempFiles::class, [$workDir, 2 * $lease]));
        $container->setAlias(ScratchFilesInterface::class, TempFiles::class);
        $container->setDefinition(SymfonyCommandRunner::class, new Definition(SymfonyCommandRunner::class, [rtrim(sys_get_temp_dir(), '/'), $engines['prlimit'], $engines['memory_limit'], $logger]));
        $container->setAlias(CommandRunnerInterface::class, SymfonyCommandRunner::class);
        $info = $engines['pdf_info'];
        $container->setDefinition(PdfInfoInspector::class, new Definition(PdfInfoInspector::class, [new Reference(CommandRunnerInterface::class), $info['binary'], $info['timeout'], $info['idle_timeout']]));
        $container->setAlias(PdfInspectorInterface::class, PdfInfoInspector::class);
        $cut = $engines['pdf_pages'];
        $container->setDefinition(PopplerPageCopier::class, new Definition(PopplerPageCopier::class, [new Reference(CommandRunnerInterface::class), new Reference(TempFiles::class), $cut['pdfseparate'], $cut['pdfunite'], $cut['timeout'], $cut['idle_timeout'], $cut['max_bytes']]));
        $container->setAlias(PdfPageCopierInterface::class, PopplerPageCopier::class);

        $mappings = [];
        foreach ($engines['csv']['mappings'] as $name => $mapping) {
            $mappings[] = new Definition(CsvMapping::class, [(string) $name, $mapping['header'], $mapping['columns'], $mapping['delimiter'], $mapping['decimal'], $mapping['thousands'], $mapping['date_format'], $mapping['currency'], $mapping['iban']]);
        }
        $container->setDefinition(Norma43Parser::class, (new Definition(Norma43Parser::class))->addTag(self::ENGINE_TAG, ['priority' => 100]));
        $container->setDefinition(Camt053Parser::class, (new Definition(Camt053Parser::class))->addTag(self::ENGINE_TAG, ['priority' => 99]));
        $container->setDefinition(OfxParser::class, (new Definition(OfxParser::class))->addTag(self::ENGINE_TAG, ['priority' => 98]));
        $container->setDefinition(CsvStatementParser::class, (new Definition(CsvStatementParser::class, [$mappings]))->addTag(self::ENGINE_TAG, ['priority' => 97]));
        $pdf = $engines['pdf_text'];
        $container->setDefinition(PdfTextEngine::class, (new Definition(PdfTextEngine::class, [new Reference(CommandRunnerInterface::class), new Reference(TempFiles::class), $pdf['binary'], $pdf['timeout'], $pdf['idle_timeout']]))->addTag(self::ENGINE_TAG, ['priority' => 50]));
        $ocr = $engines['tesseract'];
        $container->setDefinition(TesseractEngine::class, (new Definition(TesseractEngine::class, [new Reference(CommandRunnerInterface::class), new Reference(TempFiles::class), new Reference(PdfInspectorInterface::class), $ocr['binary'], $ocr['pdftoppm'], $ocr['languages'], $ocr['timeout'], $ocr['idle_timeout'], $ocr['max_pages'], $ocr['dpi'], $ocr['max_megapixels']]))->addTag(self::ENGINE_TAG, ['priority' => 10]));

        self::localModel($container, $engines);
        self::heic($container, $engines);
        $anthropic = $engines['anthropic'];
        if (!$anthropic['enabled']) {
            return;
        }
        Requirement::check(class_exists(AnthropicClient::class), 'nowo_document_extract_kit.engines.anthropic.enabled needs anthropic-ai/sdk.');
        Requirement::check(class_exists(HttpClient::class) && interface_exists(RequestFactoryInterface::class), 'nowo_document_extract_kit.engines.anthropic.enabled needs symfony/http-client and a PSR-17 implementation (nyholm/psr7).');
        $p = self::P . 'anthropic.';
        $container->setDefinition($p . 'http_client', (new Definition('Symfony\Contracts\HttpClient\HttpClientInterface'))->setFactory([HttpClient::class, 'create']));
        // The PSR-17 factories the SDK itself finds.
        $container->setDefinition(AnthropicTransport::class, new Definition(AnthropicTransport::class, [
            new Definition(RemoteCall::class, [new Reference($p . 'http_client'), $anthropic['timeout'], AnthropicTransport::MAX_RESPONSE]),
            (new Definition(ResponseFactoryInterface::class))->setFactory([Psr17FactoryDiscovery::class, 'findResponseFactory']),
            (new Definition(StreamFactoryInterface::class))->setFactory([Psr17FactoryDiscovery::class, 'findStreamFactory']),
        ]));
        $container->setDefinition(AnthropicClientFactory::class, new Definition(AnthropicClientFactory::class, [new Reference(AnthropicTransport::class), $anthropic['base_url']]));
        $container->setDefinition(AnthropicExtractor::class, (new Definition(AnthropicExtractor::class, [new Reference(AnthropicClientFactory::class), new Reference(Settings::class), $anthropic['max_tokens'], $anthropic['region'], $anthropic['retention']]))->addTag(self::ENGINE_TAG, ['priority' => 20]));
    }

    /**
     * The local vision model engine (`engines.openai_compatible`): its own HTTP client, its own outbound URL guard
     * (private addresses only with its env-only `allow_private`, DNS resolved once and pinned) and the PDF page
     * renderer.
     *
     * @param Engines $engines
     *
     * @throws InvalidArgumentException when a needed package is missing
     */
    private static function localModel(ContainerBuilder $container, array $engines): void
    {
        $local = $engines['openai_compatible'];
        if (!$local['enabled']) {
            return;
        }
        $p = self::P . 'openai_compatible.';
        Requirement::check(class_exists(HttpClient::class), 'nowo_document_extract_kit.engines.openai_compatible.enabled needs symfony/http-client.');
        Requirement::check(class_exists(OutboundUrlGuardFactory::class), 'nowo_document_extract_kit.engines.openai_compatible.enabled needs nowo-tech/outbound-url-guard-bundle.');
        $container->setDefinition($p . 'http_client', (new Definition('Symfony\Contracts\HttpClient\HttpClientInterface'))->setFactory([HttpClient::class, 'create']));
        $container->setDefinition($p . 'url_guard', new Definition(RuntimeOutboundUrlGuard::class, [
            new Definition(OutboundUrlGuardFactory::class, [new Definition(ConfiguredAllowPrivateResolver::class, [$local['allow_private']]), true, new Reference($p . 'dns')]),
        ]));
        $container->setDefinition($p . 'dns', new Definition(HostnameDnsLookup::class, [2.0]));
        $container->setDefinition(OpenAiCompatibleClient::class, new Definition(OpenAiCompatibleClient::class, [
            new Reference($p . 'http_client'),
            new Reference($p . 'url_guard'),
            $local['base_url'],
            $local['allow_private'],
            $local['allow_http'],
            $local['timeout'],
            $local['max_response_bytes'],
        ]));
        $ocr = $engines['tesseract'];
        $container->setDefinition(PopplerPageRenderer::class, new Definition(PopplerPageRenderer::class, [new Reference(CommandRunnerInterface::class), new Reference(TempFiles::class), new Reference(PdfInspectorInterface::class), $ocr['pdftoppm'], $ocr['timeout'], $ocr['idle_timeout'], $ocr['dpi'], $ocr['max_megapixels']]));
        $container->setAlias(PdfPageRendererInterface::class, PopplerPageRenderer::class);
        $container->setDefinition(OpenAiCompatibleExtractor::class, (new Definition(OpenAiCompatibleExtractor::class, [
            new Reference(OpenAiCompatibleClient::class),
            new Reference(Settings::class),
            new Reference(PdfPageRendererInterface::class),
            $local['count_in_budget'],
            $local['structured_output'],
            $local['max_pages'],
            $local['max_tokens'],
            $ocr['max_megapixels'],
            $local['region'],
            $local['retention'],
        ]))->addTag(self::ENGINE_TAG, ['priority' => 25]));
    }

    /**
     * The HEIC / HEIF converter (`engines.heic`): the libheif programs under prlimit, or the host's converter service.
     *
     * @param Engines $engines
     */
    private static function heic(ContainerBuilder $container, array $engines): void
    {
        $heic = $engines['heic'];
        if (!$heic['enabled']) {
            return;
        }
        $container->setDefinition(HeifConverter::class, new Definition(HeifConverter::class, [
            new Reference(CommandRunnerInterface::class),
            new Reference(TempFiles::class),
            $heic['heif_info'],
            $heic['heif_convert'],
            $engines['prlimit'],
            $heic['timeout'],
            $engines['tesseract']['max_megapixels'],
            $heic['max_bytes'],
            $heic['memory_limit'],
            $heic['cpu_seconds'],
            $heic['min_libheif'],
        ]));
        $container->setAlias(ImageConverterInterface::class, $heic['converter'] ?? HeifConverter::class);
    }

    /**
     * Ports with a default implementation the host may replace.
     *
     * @param Config $config
     */
    private static function ports(ContainerBuilder $container, array $config, Reference $logger, Reference $clock): void
    {
        $p = self::P;
        $container->setDefinition(UuidV7IdGenerator::class, new Definition(UuidV7IdGenerator::class));
        $container->setAlias(IdGeneratorInterface::class, UuidV7IdGenerator::class);

        $container->setDefinition(FilesystemSourceStore::class, new Definition(FilesystemSourceStore::class, [$config['storage']['directory']]));
        $container->setAlias(SourceFileStoreInterface::class, $config['storage']['service'] ?? FilesystemSourceStore::class);

        $clamd = $config['scanner']['clamd'];
        $container->setDefinition(ClamdScanner::class, new Definition(ClamdScanner::class, [$clamd['dsn'], $clamd['connect_timeout'], $clamd['read_timeout']]));
        $container->setAlias(MalwareScannerInterface::class, $config['scanner']['service'] ?? ClamdScanner::class);

        $container->setDefinition(ConfiguredTenantPolicy::class, new Definition(ConfiguredTenantPolicy::class, [$config['remote']['tenants'], $config['auto_approval']['tenants']]));
        $container->setAlias(TenantPolicyInterface::class, $config['remote']['tenant_policy'] ?? ConfiguredTenantPolicy::class);

        $container->setDefinition(DbalBudgetGuard::class, new Definition(DbalBudgetGuard::class, [new Reference($p . 'connection'), new Reference(TableNames::class), new Reference(Settings::class), new Reference(WriteRunnerInterface::class), $clock]));
        $container->setAlias(ExtractionBudgetGuardInterface::class, $config['remote']['budget_guard'] ?? DbalBudgetGuard::class);

        $container->setDefinition(NullPartyResolver::class, new Definition(NullPartyResolver::class));
        $container->setAlias(PartyResolverInterface::class, $config['party_resolver'] ?? NullPartyResolver::class);
        $container->setDefinition(OpenSubjectAccess::class, new Definition(OpenSubjectAccess::class));
        $container->setAlias(SubjectAccessInterface::class, $config['subject_access'] ?? OpenSubjectAccess::class);

        $container->setDefinition(SecurityActorResolver::class, new Definition(SecurityActorResolver::class, [new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE)]));
        $container->setAlias(ActorResolverInterface::class, $config['actor_resolver'] ?? SecurityActorResolver::class);
        $container->setDefinition(DefaultTenantResolver::class, new Definition(DefaultTenantResolver::class, [$config['tenant']['default']]));
        $container->setAlias(TenantResolverInterface::class, $config['tenant']['resolver'] ?? DefaultTenantResolver::class);
    }

    /**
     * The queue: Messenger when enabled, else synchronous processing.
     *
     * @param array{enabled: bool, bus: string, transport: string|null} $messenger
     */
    private static function queue(ContainerBuilder $container, array $messenger): Reference
    {
        if (!$messenger['enabled']) {
            $container->setDefinition(SynchronousQueue::class, new Definition(SynchronousQueue::class, [new ServiceClosureArgument(new Reference(ExtractionPipeline::class))]));
            $container->setAlias(ExtractionQueueInterface::class, SynchronousQueue::class);

            return new Reference(ExtractionQueueInterface::class);
        }
        Requirement::check(interface_exists(MessageBusInterface::class), 'nowo_document_extract_kit.messenger.enabled needs symfony/messenger.');
        $container->setDefinition(MessengerExtractionQueue::class, new Definition(MessengerExtractionQueue::class, [new Reference($messenger['bus']), $messenger['transport']]));
        $container->setAlias(ExtractionQueueInterface::class, MessengerExtractionQueue::class);
        $container->setDefinition(ProcessExtractionHandler::class, (new Definition(ProcessExtractionHandler::class, [new Reference(ExtractionPipeline::class)]))
            ->addTag('messenger.message_handler', ['handles' => ProcessExtraction::class]));

        return new Reference(ExtractionQueueInterface::class);
    }

    /**
     * Console commands.
     *
     * @param Engines $engines
     */
    private static function commands(ContainerBuilder $container, ?string $tenant, array $engines): void
    {
        $tools = [
            'pdfinfo'     => $engines['pdf_info']['binary'],
            'pdfseparate' => $engines['pdf_pages']['pdfseparate'],
            'pdfunite'    => $engines['pdf_pages']['pdfunite'],
            'pdftotext'   => $engines['pdf_text']['binary'],
            'pdftoppm'    => $engines['tesseract']['pdftoppm'],
            'tesseract'   => $engines['tesseract']['binary'],
            'prlimit'     => $engines['prlimit'],
        ];
        // The libheif programs are listed (and needed) only while the bundle's own converter is on.
        $heic = $engines['heic']['enabled'] && $engines['heic']['converter'] === null;
        if ($heic) {
            $tools += ['heif-info' => $engines['heic']['heif_info'], 'heif-convert' => $engines['heic']['heif_convert']];
        }
        $commands = [
            IntakeCommand::class       => [new Reference(IntakeService::class), $tenant],
            ProcessCommand::class      => [new Reference(ExtractionPipeline::class)],
            MaintenanceCommand::class  => [new Reference(Maintenance::class)],
            EnginesCommand::class      => [new Reference(EngineRegistry::class), new Reference(Settings::class), $tenant, $tools, $engines['memory_limit'], $heic ? new Reference(HeifConverter::class) : null],
            SettingsCommand::class     => [new Reference(Settings::class), $tenant],
            ExportCommand::class       => [new Reference(ExportService::class), $tenant],
            PersonalDataCommand::class => [new Reference(PersonalData::class), $tenant],
            MaskCardsCommand::class    => [new Reference(DbalCardMasker::class)],
        ];
        foreach ($commands as $class => $arguments) {
            $container->setDefinition($class, (new Definition($class, $arguments))->addTag('console.command'));
        }
    }

    /**
     * The review pages.
     *
     * @param Config $config
     */
    private static function ui(ContainerBuilder $container, array $config): void
    {
        $ui = $config['ui'];
        $container->setParameter(CsrfProtectionPass::UI_PARAMETER, $ui['enabled']);
        // Always registered, so a routes import of type nowo_document_extract_kit(_api) stays valid while it is off.
        $container->setDefinition(DocumentExtractRouteLoader::class, (new Definition(DocumentExtractRouteLoader::class, [
            $ui['enabled'] ? $ui['path_prefix'] : null,
            '%kernel.environment%',
            $config['api']['enabled'] ? $config['api']['path_prefix'] : null,
        ]))->addTag('routing.loader'));
        if (!$ui['enabled']) {
            return;
        }
        $security = $config['security'];
        Requirement::check(class_exists(Environment::class), 'nowo_document_extract_kit.ui.enabled needs twig/twig (symfony/twig-bundle).');
        Requirement::check(interface_exists(FormFactoryInterface::class) && class_exists(File::class), 'nowo_document_extract_kit.ui.enabled needs symfony/form and symfony/validator.');
        Requirement::check(class_exists(ListPage::class), 'nowo_document_extract_kit.ui.enabled needs nowo-tech/ui-kit-bundle.');
        Requirement::check(class_exists(FormKitConfig::class), 'nowo_document_extract_kit.ui.enabled needs nowo-tech/form-kit-bundle.');
        Requirement::check($security['allow_unauthenticated'] || interface_exists(AuthorizationCheckerInterface::class), 'nowo_document_extract_kit.ui.enabled needs symfony/security-bundle.');
        self::guard($container, $security);
        $container->setDefinition(UiOptions::class, new Definition(UiOptions::class, [$ui['layout'], $ui['per_page'], $ui['breadcrumbs']]));
        $container->setDefinition(DocumentExtractController::class, (new Definition(DocumentExtractController::class, [
            new Reference(DocumentExtractGuard::class),
            new Reference(ExtractionQueries::class),
            new Reference(IntakeService::class),
            new Reference(ReviewService::class),
            new Reference(ExportService::class),
            new Reference(Settings::class),
            new Reference('twig'),
            new Reference('form.factory'),
            new Reference('router'),
            new Reference(UiOptions::class),
            new Reference(SubjectAccessInterface::class),
            new Reference(Auditor::class),
            new Reference(RemoteDialogResponder::class),
            new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('clock'),
            new Reference(ThreeWayMatcher::class),
        ]))->setPublic(true)->addTag('controller.service_arguments'));
        foreach ([UploadType::class, ReviewType::class, RowType::class, DecisionType::class] as $type) {
            $container->setDefinition($type, (new Definition($type))->addTag('form.type'));
        }
    }

    /**
     * The REST API (`api.*`): the controller, its presenter and options, and the container parameter
     * `nowo_document_extract_kit.api_prefix` (the full path of the routes, for the host's `security.yaml`).
     *
     * @param Config $config
     */
    private static function api(ContainerBuilder $container, array $config, Reference $clock): void
    {
        $api = $config['api'];
        $container->setParameter(self::P . 'api_prefix', rtrim($api['path_prefix'], '/') . DocumentExtractRouteLoader::API_PATH);
        if (!$api['enabled']) {
            return;
        }
        $security = $config['security'];
        Requirement::check($security['allow_unauthenticated'] || interface_exists(AuthorizationCheckerInterface::class), 'nowo_document_extract_kit.api.enabled needs symfony/security-bundle.');
        Requirement::check($api['rate_limiter'] === null || interface_exists(RateLimiterFactoryInterface::class), 'nowo_document_extract_kit.api.rate_limiter needs symfony/rate-limiter.');
        self::guard($container, $security);
        $container->setDefinition(ApiDocumentPresenter::class, new Definition(ApiDocumentPresenter::class, [new Reference(SubjectAccessInterface::class)]));
        $container->setDefinition(ApiOptions::class, new Definition(ApiOptions::class, [$api['require_authorization_header'], $api['per_page'], $api['allowed_auth_schemes']]));
        $container->setDefinition(DocumentExtractApiController::class, (new Definition(DocumentExtractApiController::class, [
            new Reference(DocumentExtractGuard::class),
            new Reference(ExtractionQueries::class),
            new Reference(IntakeService::class),
            new Reference(ReviewService::class),
            new Reference(ExportService::class),
            new Reference(Settings::class),
            new Reference(ApiDocumentPresenter::class),
            new Reference('router'),
            new Reference(Auditor::class),
            $clock,
            new Reference(ApiOptions::class),
            $api['rate_limiter'] === null ? null : new Reference($api['rate_limiter']),
            new Reference(ThreeWayMatcher::class),
        ]))->setPublic(true)->addTag('controller.service_arguments'));
    }

    /**
     * The access checker (role based, allow-all for demos, or the host's) and the guard of the pages and the API.
     *
     * @param array{access_roles: list<string>, review_roles: list<string>, access_checker: string|null, allow_unauthenticated: bool} $security
     */
    private static function guard(ContainerBuilder $container, array $security): void
    {
        if ($container->hasDefinition(DocumentExtractGuard::class)) {
            return;
        }
        $checker = $security['access_checker'];
        if ($checker === 'allow_all') {
            $container->setDefinition(AllowAllAccessChecker::class, new Definition(AllowAllAccessChecker::class));
            $checker = AllowAllAccessChecker::class;
        } elseif ($checker === null) {
            $container->setDefinition(RoleAccessChecker::class, new Definition(RoleAccessChecker::class, [new Reference('security.authorization_checker'), $security['access_roles'], $security['review_roles']]));
            $checker = RoleAccessChecker::class;
        }
        $container->setAlias(AccessCheckerInterface::class, $checker);
        $container->setDefinition(DocumentExtractGuard::class, new Definition(DocumentExtractGuard::class, [
            new Reference(ActorResolverInterface::class),
            new Reference(TenantResolverInterface::class),
            new Reference(AccessCheckerInterface::class),
            new Reference(Auditor::class),
            $security['allow_unauthenticated'],
        ]));
    }

    /**
     * The audit sink (log by default; the audit bundle's action log when `audit.auditkit` and its recorder exist,
     * decided by {@see AuditSinkPass}; a host sink with `audit.sink`) and the auditor.
     *
     * @param array{auditkit: bool, sink: string|null, log_level: string} $audit
     */
    private static function audit(ContainerBuilder $container, array $audit, Reference $logger): void
    {
        $container->setDefinition(PsrLogAuditSink::class, (new Definition(PsrLogAuditSink::class, [$logger, $audit['log_level']]))->addTag('monolog.logger', ['channel' => 'document_extract']));
        $container->setAlias(DocumentExtractAuditSinkInterface::class, $audit['sink'] ?? PsrLogAuditSink::class);
        if ($audit['sink'] === null && $audit['auditkit'] && interface_exists(ActionLogRecorderInterface::class)) {
            $container->setDefinition(AuditKitAuditSink::class, new Definition(AuditKitAuditSink::class, [new Reference(ActionLogRecorderInterface::class)]));
        }
        $container->setDefinition(Auditor::class, (new Definition(Auditor::class, [new Reference(DocumentExtractAuditSinkInterface::class), $logger]))->addTag('monolog.logger', ['channel' => 'document_extract']));
    }

    /**
     * Refuses a processing lease shorter than the built-in engines may run (a document would be re-queued while its
     * worker still waits for a paid call). Host engines' timeouts are the host's to fit in.
     *
     * @param Config $config
     *
     * @throws InvalidArgumentException
     */
    private static function checkLease(array $config): void
    {
        $engines   = $config['engines'];
        $tesseract = $engines['tesseract'];
        $anthropic = $engines['anthropic'];
        $local     = $engines['openai_compatible'];
        $needed    = $engines['pdf_text']['timeout'] + $engines['pdf_info']['timeout'] + $tesseract['timeout'] * ($tesseract['max_pages'] + 1)
            + ($anthropic['enabled'] ? $anthropic['timeout'] + 2 * $engines['pdf_pages']['timeout'] : 0)
            + ($local['enabled'] ? $local['timeout'] + $tesseract['timeout'] + 2 * $engines['pdf_pages']['timeout'] : 0);
        if ($config['routing']['processing_lease'] < $needed) {
            throw new InvalidArgumentException(sprintf('nowo_document_extract_kit.routing.processing_lease (%d s) must cover the engine timeouts (%d s).', $config['routing']['processing_lease'], (int) ceil($needed)));
        }
    }
}
