<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection;

use Anthropic\Client as AnthropicClient;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\EngineRegistry;
use Nowo\DocumentExtractKitBundle\Application\ExportService;
use Nowo\DocumentExtractKitBundle\Application\ExtractionPipeline;
use Nowo\DocumentExtractKitBundle\Application\ExtractionQueries;
use Nowo\DocumentExtractKitBundle\Application\IntakeService;
use Nowo\DocumentExtractKitBundle\Application\Maintenance;
use Nowo\DocumentExtractKitBundle\Application\PartyMatcher;
use Nowo\DocumentExtractKitBundle\Application\PersonalData;
use Nowo\DocumentExtractKitBundle\Application\ReviewService;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Bridge\Anthropic\AnthropicClientFactory;
use Nowo\DocumentExtractKitBundle\Bridge\Anthropic\AnthropicExtractor;
use Nowo\DocumentExtractKitBundle\Bridge\Messenger\MessengerExtractionQueue;
use Nowo\DocumentExtractKitBundle\Bridge\Messenger\ProcessDocument;
use Nowo\DocumentExtractKitBundle\Bridge\Messenger\ProcessDocumentHandler;
use Nowo\DocumentExtractKitBundle\Bridge\RuntimeSetting\RuntimeSettingConfigProvider;
use Nowo\DocumentExtractKitBundle\Domain\Port\AccessCheckerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ActorResolverInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractKitConfigProviderInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExportFormatterInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionBudgetGuardInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionQueueInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\IdGeneratorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\MalwareScannerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\PartyResolverInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\SourceFileStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantPolicyInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantResolverInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\InvoiceType;
use Nowo\DocumentExtractKitBundle\Domain\Type\ReceiptType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Config\ConfiguredConfigProvider;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\ConnectionOnlyRegistry;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalBudgetGuard;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalExtractionStore;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalWriteRunner;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\SchemaMetadataListener;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\Camt053Parser;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\CsvMapping;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\CsvStatementParser;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\Norma43Parser;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\OfxParser;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\PdfTextEngine;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\TesseractEngine;
use Nowo\DocumentExtractKitBundle\Infrastructure\Export\CsvExportFormatter;
use Nowo\DocumentExtractKitBundle\Infrastructure\Export\JsonExportFormatter;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\CommandRunnerInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Process\SymfonyCommandRunner;
use Nowo\DocumentExtractKitBundle\Infrastructure\Scanner\ClamdScanner;
use Nowo\DocumentExtractKitBundle\Infrastructure\Storage\FilesystemSourceStore;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\ConfiguredTenantPolicy;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\NullPartyResolver;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\SynchronousQueue;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\TempFiles;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\UuidV7IdGenerator;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\EnginesCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\ExportCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\IntakeCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\MaintenanceCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\PersonalDataCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\ProcessCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\SettingsCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\DocumentExtractController;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\UiOptions;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\CsrfProtectionPass;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\RuntimeSettingsPass;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\DecisionType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\ReviewType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\UploadType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Routing\DocumentExtractRouteLoader;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\AllowAllAccessChecker;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\DefaultTenantResolver;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\DocumentExtractGuard;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\RoleAccessChecker;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\SecurityActorResolver;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\RuntimeSettingContract\Bridge\Symfony\DependencyInjection\RuntimeSettingsConfiguration;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingResolver;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingType;
use Nowo\RuntimeSettingContract\Contract\Validator\IntRange;
use Nowo\RuntimeSettingContract\Contract\Validator\SingleLineString;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnit;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitPolicy;
use Nowo\UiKitBundle\View\ListPage;
use Psr\Http\Message\RequestFactoryInterface;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\Messenger\MessageBusInterface;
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
        'remote_daily_calls' => [RuntimeSettingType::Int, [0, 100000]],
        'remote_daily_pages' => [RuntimeSettingType::Int, [0, 1000000]],
        'max_pages'          => [RuntimeSettingType::Int, [1, 500]],
        'max_bytes'          => [RuntimeSettingType::Int, [1024, 104857600]],
        'retention_days'     => [RuntimeSettingType::Int, [1, 3650]],
        'anthropic_model'    => [RuntimeSettingType::String, null],
        'anthropic_api_key'  => [RuntimeSettingType::String, null],
    ];

    /**
     * Registers the services.
     *
     * @param array<string, mixed> $config the processed configuration
     *
     * @throws InvalidArgumentException when an option is on without its package
     */
    public static function register(ContainerBuilder $container, array $config): void
    {
        $p      = self::P;
        $logger = new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $events = new Reference('event_dispatcher');
        $clock  = new Reference('clock');

        $container->registerForAutoconfiguration(DocumentExtractorInterface::class)->addTag(self::ENGINE_TAG);
        $container->registerForAutoconfiguration(DocumentTypeInterface::class)->addTag(self::TYPE_TAG);
        $container->registerForAutoconfiguration(ExportFormatterInterface::class)->addTag(self::FORMATTER_TAG);

        self::storage($container, $config['doctrine'], $logger, $clock);
        self::settings($container, $config);

        foreach ([InvoiceType::class, ReceiptType::class, BankStatementType::class] as $type) {
            $container->setDefinition($type, (new Definition($type))->addTag(self::TYPE_TAG));
        }
        $container->setDefinition(DocumentTypeRegistry::class, new Definition(DocumentTypeRegistry::class, [new TaggedIteratorArgument(self::TYPE_TAG)]));
        self::engines($container, $config['engines']);
        $container->setDefinition(EngineRegistry::class, new Definition(EngineRegistry::class, [new TaggedIteratorArgument(self::ENGINE_TAG), $config['routing']['prefer'], $config['engines']['disabled']]))->setPublic(true);

        $container->setDefinition(JsonExportFormatter::class, (new Definition(JsonExportFormatter::class))->addTag(self::FORMATTER_TAG));
        $export = $config['export'];
        $container->setDefinition(CsvExportFormatter::class, (new Definition(CsvExportFormatter::class, [$export['csv_delimiter'] === 'tab' ? "\t" : $export['csv_delimiter'], $export['csv_decimal'], $export['csv_bom']]))->addTag(self::FORMATTER_TAG));

        self::ports($container, $config, $logger, $clock);
        $queue = self::queue($container, $config['messenger']);

        $container->setDefinition(PartyMatcher::class, new Definition(PartyMatcher::class, [new Reference(PartyResolverInterface::class), $logger]));
        $container->setDefinition(IntakeService::class, (new Definition(IntakeService::class, [
            new Reference(ExtractionStoreInterface::class),
            new Reference(SourceFileStoreInterface::class),
            new Reference(MalwareScannerInterface::class),
            new Reference(DocumentTypeRegistry::class),
            new Reference(Settings::class),
            new Reference(IdGeneratorInterface::class),
            new Reference(WriteRunnerInterface::class),
            $queue,
            $clock,
            $logger,
        ]))->setPublic(true)->addTag('monolog.logger', ['channel' => 'document_extract']));
        $container->setDefinition(ExtractionPipeline::class, (new Definition(ExtractionPipeline::class, [
            new Reference(ExtractionStoreInterface::class),
            new Reference(SourceFileStoreInterface::class),
            new Reference(DocumentTypeRegistry::class),
            new Reference(EngineRegistry::class),
            new Reference(Settings::class),
            new Reference(TenantPolicyInterface::class),
            new Reference(ExtractionBudgetGuardInterface::class),
            new Reference(PartyMatcher::class),
            new Reference(WriteRunnerInterface::class),
            $queue,
            $events,
            $clock,
            $logger,
        ]))->setPublic(true)->addTag('monolog.logger', ['channel' => 'document_extract']));
        $container->setDefinition(ReviewService::class, new Definition(ReviewService::class, [
            new Reference(ExtractionStoreInterface::class),
            new Reference(DocumentTypeRegistry::class),
            new Reference(PartyMatcher::class),
            new Reference(WriteRunnerInterface::class),
            $events,
            $clock,
        ]))->setPublic(true);
        $container->setDefinition(ExportService::class, new Definition(ExportService::class, [
            new Reference(ExtractionStoreInterface::class),
            new Reference(DocumentTypeRegistry::class),
            new TaggedIteratorArgument(self::FORMATTER_TAG),
            $export['max_documents'],
        ]))->setPublic(true);
        $container->setDefinition(PersonalData::class, new Definition(PersonalData::class, [
            new Reference(ExtractionStoreInterface::class),
            new Reference(SourceFileStoreInterface::class),
            new Reference(WriteRunnerInterface::class),
            $clock,
        ]))->setPublic(true);
        $container->setDefinition(Maintenance::class, (new Definition(Maintenance::class, [
            new Reference(ExtractionStoreInterface::class),
            new Reference(SourceFileStoreInterface::class),
            new Reference(Settings::class),
            new Reference(WriteRunnerInterface::class),
            $queue,
            $clock,
            $logger,
        ]))->setPublic(true)->addTag('monolog.logger', ['channel' => 'document_extract']));
        $container->setDefinition(ExtractionQueries::class, new Definition(ExtractionQueries::class, [
            new Reference(ExtractionStoreInterface::class),
            new Reference(SourceFileStoreInterface::class),
            new Reference(DocumentTypeRegistry::class),
        ]))->setPublic(true);

        self::commands($container, $config['tenant']['default']);
        self::ui($container, $config);
    }

    /**
     * Connection, tables, store, write unit and the mapping listener.
     *
     * @param array<string, mixed> $doctrine
     */
    private static function storage(ContainerBuilder $container, array $doctrine, Reference $logger, Reference $clock): void
    {
        $p       = self::P;
        $manager = $doctrine['entity_manager'];
        $container->setAlias($p . 'entity_manager', is_string($manager) && $manager !== '' ? sprintf('doctrine.orm.%s_entity_manager', $manager) : 'doctrine.orm.entity_manager');
        $container->setDefinition($p . 'connection', (new Definition('Doctrine\DBAL\Connection'))->setFactory([new Reference($p . 'entity_manager'), 'getConnection']));
        $container->setDefinition(TableNames::class, new Definition(TableNames::class, [$doctrine['table_prefix']]));
        $container->setDefinition(DbalExtractionStore::class, new Definition(DbalExtractionStore::class, [new Reference($p . 'connection'), new Reference(TableNames::class)]));
        $container->setAlias(ExtractionStoreInterface::class, DbalExtractionStore::class)->setPublic(true);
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
        $container->setDefinition(SchemaMetadataListener::class, (new Definition(SchemaMetadataListener::class, [$doctrine['table_prefix']]))
            ->addTag('doctrine.event_listener', ['event' => 'loadClassMetadata']));
    }

    /**
     * The settings port (configured values, or runtime settings when a source other than env is chosen) and
     * {@see Settings}.
     *
     * @param array<string, mixed> $config
     */
    private static function settings(ContainerBuilder $container, array $config): void
    {
        $p          = self::P;
        $anthropic  = $config['engines']['anthropic'];
        $configured = [
            'remote_daily_calls' => $config['remote']['daily_calls'],
            'remote_daily_pages' => $config['remote']['daily_pages'],
            'max_pages'          => $config['intake']['max_pages'],
            'max_bytes'          => $config['intake']['max_bytes'],
            'retention_days'     => $config['retention']['days'],
            'anthropic_model'    => $anthropic['model'],
            'anthropic_api_key'  => $anthropic['api_key'],
        ];
        $container->setDefinition(ConfiguredConfigProvider::class, new Definition(ConfiguredConfigProvider::class, \array_values($configured)));

        $runtime     = $config['runtime'];
        $usesRuntime = false;
        $definitions = [];
        foreach (self::RUNTIME_TYPES as $name => [$type, $range]) {
            $validator = $p . 'runtime.validator.' . $name;
            $container->setDefinition($validator, $range === null ? new Definition(SingleLineString::class, [$name === 'anthropic_api_key' ? 512 : 64]) : new Definition(IntRange::class, $range));
            RuntimeSettingsConfiguration::registerDefinition($container, $p . 'runtime.' . $name, $runtime[$name], $type, $configured[$name], $name === 'anthropic_api_key', $validator, null, false, $name === 'anthropic_api_key' ? 512 : null);
            $definitions[$name] = new Reference($p . 'runtime.' . $name);
            $usesRuntime        = $usesRuntime || $runtime[$name]['source'] !== 'env';
        }
        $container->setParameter(RuntimeSettingsPass::PARAMETER, $usesRuntime);
        if ($usesRuntime) {
            $container->setDefinition(RuntimeSettingConfigProvider::class, new Definition(RuntimeSettingConfigProvider::class, [new Reference(RuntimeSettingResolver::class), $definitions]));
        }
        $container->setAlias(DocumentExtractKitConfigProviderInterface::class, $usesRuntime ? RuntimeSettingConfigProvider::class : ConfiguredConfigProvider::class)->setPublic(true);

        $container->setDefinition(Settings::class, new Definition(Settings::class, [
            new Reference(DocumentExtractKitConfigProviderInterface::class),
            $config['remote']['enabled'],
            $config['routing']['accept_confidence'],
            $config['routing']['max_attempts'],
            $config['routing']['retry_delay'],
            $config['remote']['max_pages'],
        ]))->setPublic(true);
    }

    /**
     * The built-in engines.
     *
     * @param array<string, mixed> $engines
     */
    private static function engines(ContainerBuilder $container, array $engines): void
    {
        $workDir = is_string($engines['work_dir']) && $engines['work_dir'] !== '' ? $engines['work_dir'] : rtrim(sys_get_temp_dir(), '/') . '/nowo-document-extract';
        $container->setDefinition(TempFiles::class, new Definition(TempFiles::class, [$workDir]));
        $container->setDefinition(SymfonyCommandRunner::class, new Definition(SymfonyCommandRunner::class, [rtrim(sys_get_temp_dir(), '/')]));
        $container->setAlias(CommandRunnerInterface::class, SymfonyCommandRunner::class);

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
        $container->setDefinition(TesseractEngine::class, (new Definition(TesseractEngine::class, [new Reference(CommandRunnerInterface::class), new Reference(TempFiles::class), $ocr['binary'], $ocr['pdftoppm'], $ocr['languages'], $ocr['timeout'], $ocr['idle_timeout'], $ocr['max_pages']]))->addTag(self::ENGINE_TAG, ['priority' => 10]));

        $anthropic = $engines['anthropic'];
        if (!$anthropic['enabled']) {
            return;
        }
        Requirement::check(class_exists(AnthropicClient::class), 'nowo_document_extract_kit.engines.anthropic.enabled needs anthropic-ai/sdk.');
        Requirement::check(class_exists(Psr18Client::class) && interface_exists(RequestFactoryInterface::class), 'nowo_document_extract_kit.engines.anthropic.enabled needs symfony/http-client and a PSR-17 implementation (nyholm/psr7).');
        $http = (new Definition('Symfony\Contracts\HttpClient\HttpClientInterface'))->setFactory([HttpClient::class, 'create'])->setArguments([['timeout' => $anthropic['connect_timeout'], 'max_duration' => $anthropic['timeout']]]);
        $container->setDefinition(AnthropicClientFactory::class, new Definition(AnthropicClientFactory::class, [new Definition(Psr18Client::class, [$http]), $anthropic['base_url'], $anthropic['max_retries'], $anthropic['timeout']]));
        $container->setDefinition(AnthropicExtractor::class, (new Definition(AnthropicExtractor::class, [new Reference(AnthropicClientFactory::class), new Reference(Settings::class), $anthropic['max_tokens'], $anthropic['region'], $anthropic['retention']]))->addTag(self::ENGINE_TAG, ['priority' => 20]));
    }

    /**
     * Ports with a default implementation the host may replace.
     *
     * @param array<string, mixed> $config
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

        $container->setDefinition(ConfiguredTenantPolicy::class, new Definition(ConfiguredTenantPolicy::class, [$config['remote']['tenants']]));
        $container->setAlias(TenantPolicyInterface::class, $config['remote']['tenant_policy'] ?? ConfiguredTenantPolicy::class);

        $container->setDefinition(DbalBudgetGuard::class, new Definition(DbalBudgetGuard::class, [new Reference($p . 'connection'), new Reference(TableNames::class), new Reference(Settings::class), new Reference(WriteRunnerInterface::class), $clock]));
        $container->setAlias(ExtractionBudgetGuardInterface::class, $config['remote']['budget_guard'] ?? DbalBudgetGuard::class);

        $container->setDefinition(NullPartyResolver::class, new Definition(NullPartyResolver::class));
        $container->setAlias(PartyResolverInterface::class, $config['party_resolver'] ?? NullPartyResolver::class);

        $container->setDefinition(SecurityActorResolver::class, new Definition(SecurityActorResolver::class, [new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE)]));
        $container->setAlias(ActorResolverInterface::class, $config['actor_resolver'] ?? SecurityActorResolver::class);
        $container->setDefinition(DefaultTenantResolver::class, new Definition(DefaultTenantResolver::class, [$config['tenant']['default']]));
        $container->setAlias(TenantResolverInterface::class, $config['tenant']['resolver'] ?? DefaultTenantResolver::class);
    }

    /**
     * The queue: Messenger when enabled, else synchronous processing.
     *
     * @param array<string, mixed> $messenger
     */
    private static function queue(ContainerBuilder $container, array $messenger): Reference
    {
        if (!$messenger['enabled']) {
            $container->setDefinition(SynchronousQueue::class, new Definition(SynchronousQueue::class, [new ServiceClosureArgument(new Reference(ExtractionPipeline::class))]));
            $container->setAlias(ExtractionQueueInterface::class, SynchronousQueue::class);

            return new Reference(ExtractionQueueInterface::class);
        }
        Requirement::check(interface_exists(MessageBusInterface::class), 'nowo_document_extract_kit.messenger.enabled needs symfony/messenger.');
        $container->setDefinition(MessengerExtractionQueue::class, new Definition(MessengerExtractionQueue::class, [new Reference($messenger['bus'])]));
        $container->setAlias(ExtractionQueueInterface::class, MessengerExtractionQueue::class);
        $container->setDefinition(ProcessDocumentHandler::class, (new Definition(ProcessDocumentHandler::class, [new Reference(ExtractionPipeline::class)]))
            ->addTag('messenger.message_handler', ['handles' => ProcessDocument::class]));

        return new Reference(ExtractionQueueInterface::class);
    }

    /**
     * Console commands.
     */
    private static function commands(ContainerBuilder $container, string $tenant): void
    {
        $commands = [
            IntakeCommand::class       => [new Reference(IntakeService::class), $tenant],
            ProcessCommand::class      => [new Reference(ExtractionPipeline::class)],
            MaintenanceCommand::class  => [new Reference(Maintenance::class)],
            EnginesCommand::class      => [new Reference(EngineRegistry::class), new Reference(Settings::class)],
            SettingsCommand::class     => [new Reference(Settings::class)],
            ExportCommand::class       => [new Reference(ExportService::class), $tenant],
            PersonalDataCommand::class => [new Reference(PersonalData::class)],
        ];
        foreach ($commands as $class => $arguments) {
            $container->setDefinition($class, (new Definition($class, $arguments))->addTag('console.command'));
        }
    }

    /**
     * The review pages.
     *
     * @param array<string, mixed> $config
     */
    private static function ui(ContainerBuilder $container, array $config): void
    {
        $ui = $config['ui'];
        $container->setParameter(CsrfProtectionPass::UI_PARAMETER, $ui['enabled']);
        // Always registered, so a routes import of type nowo_document_extract_kit stays valid while the UI is off.
        $container->setDefinition(DocumentExtractRouteLoader::class, (new Definition(DocumentExtractRouteLoader::class, [$ui['enabled'] ? $ui['path_prefix'] : null, '%kernel.environment%']))->addTag('routing.loader'));
        if (!$ui['enabled']) {
            return;
        }
        $security = $config['security'];
        Requirement::check(class_exists(Environment::class), 'nowo_document_extract_kit.ui.enabled needs twig/twig (symfony/twig-bundle).');
        Requirement::check(interface_exists(FormFactoryInterface::class) && class_exists(File::class), 'nowo_document_extract_kit.ui.enabled needs symfony/form and symfony/validator.');
        Requirement::check(class_exists(ListPage::class), 'nowo_document_extract_kit.ui.enabled needs nowo-tech/ui-kit-bundle.');
        Requirement::check(class_exists(FormKitConfig::class), 'nowo_document_extract_kit.ui.enabled needs nowo-tech/form-kit-bundle.');
        Requirement::check($security['allow_unauthenticated'] || interface_exists(AuthorizationCheckerInterface::class), 'nowo_document_extract_kit.ui.enabled needs symfony/security-bundle.');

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
            $security['allow_unauthenticated'],
        ]));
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
            new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->setPublic(true)->addTag('controller.service_arguments'));
        foreach ([UploadType::class, ReviewType::class, DecisionType::class] as $type) {
            $container->setDefinition($type, (new Definition($type))->addTag('form.type'));
        }
    }
}
