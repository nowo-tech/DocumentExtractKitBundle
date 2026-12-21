<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection;

use Nowo\DocumentExtractKitBundle\Application\AutoApproval;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Application\ThreeWayMatcher;
use Nowo\DocumentExtractKitBundle\Bridge\Anthropic\AnthropicClientFactory;
use Nowo\DocumentExtractKitBundle\Bridge\OpenAiCompatible\OpenAiCompatibleClient;
use Nowo\DocumentExtractKitBundle\Domain\Document\PartyKeys;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\CsvMapping;
use Nowo\DocumentExtractKitBundle\Infrastructure\Scanner\ClamdScanner;
use Nowo\RuntimeSettingContract\Bridge\Symfony\DependencyInjection\RuntimeSettingsConfiguration;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;

use function is_array;
use function is_string;
use function preg_match;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;

/**
 * The strict configuration tree of `nowo_document_extract_kit` (REQ-SF-006). Unknown keys are refused; ranges and
 * cross-field rules fail the container build. Settings that may come from the database are listed in `runtime`
 * (nowo-tech/runtime-setting-contract); every other value, and every env-only switch, is read from here only.
 */
final class ConfigurationTree
{
    /**
     * Default `engines.heic.min_libheif`: the first libheif release with the fixes of the latest known decoder flaws
     * (CVE-2026-32740 grid tiles, CVE-2026-32741 mask images; 1.21.0 fixed CVE-2025-68431 and CVE-2025-65586).
     */
    public const MIN_LIBHEIF = '1.22.0';

    /** Role list of the defaults. */
    private const ADMIN = ['ROLE_ADMIN'];

    /** The settings that may be served at runtime, with their default runtime ids. */
    public const RUNTIME = [
        'remote_daily_calls'        => ['key' => 'document_extract.remote_daily_calls'],
        'remote_daily_pages'        => ['key' => 'document_extract.remote_daily_pages'],
        'max_pages'                 => ['key' => 'document_extract.max_pages'],
        'max_bytes'                 => ['key' => 'document_extract.max_bytes'],
        'retention_days'            => ['key' => 'document_extract.retention_days'],
        'pending_retention_days'    => ['key' => 'document_extract.pending_retention_days'],
        'anthropic_model'           => ['key' => 'document_extract.anthropic_model'],
        'anthropic_api_key'         => ['key' => 'document_extract.anthropic_api_key'],
        'openai_compatible_model'   => ['key' => 'document_extract.openai_compatible_model'],
        'openai_compatible_api_key' => ['key' => 'document_extract.openai_compatible_api_key'],
    ];

    /**
     * Defines the tree under the root node.
     */
    public static function define(ArrayNodeDefinition $root): void
    {
        $children = $root->children();
        self::core($children);
        self::engines($children);
        self::remote($children);
        self::autoApproval($children);
        self::threeWayMatch($children);
        self::security($children);
        self::ui($children);
        self::api($children);
        $children->end();
        RuntimeSettingsConfiguration::appendTo($root, self::RUNTIME);

        $root
            ->validate()
                ->ifTrue(static function (mixed $config): bool {
                    $security = is_array($config) && is_array($config['security'] ?? null) ? $config['security'] : [];

                    return ($security['access_checker'] ?? null) === 'allow_all' && ($security['allow_unauthenticated'] ?? false) !== true;
                })
                ->thenInvalid('nowo_document_extract_kit.security.access_checker: allow_all needs allow_unauthenticated: true (demos only).')
            ->end();
    }

    /**
     * `tenant`, `settings_provider`, `subject_access`, `actor_resolver`, `party_resolver`, `doctrine`, `intake`,
     * `storage`, `scanner`, `retention`, `routing`, `export`, `messenger`, `audit`.
     */
    private static function core(NodeBuilder $children): void
    {
        $children
            ->arrayNode('tenant')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('default')->info('Tenant of single-tenant hosts (and of the console by default).')->defaultValue('default')->cannotBeEmpty()->end()
                    ->scalarNode('resolver')->info('Service id of a TenantResolverInterface (the tenant of the current web request).')->defaultNull()->end()
                    ->enumNode('required')->info('Refuse work without a tenant instead of using tenant.default (null: on when a resolver is set). Console commands then need --tenant.')->values([null, true, false])->defaultNull()->end()
                ->end()
            ->end()
            ->scalarNode('settings_provider')->info('Service id of a DocumentExtractKitConfigProviderInterface answering per tenant (default: this configuration, or the runtime settings).')->defaultNull()->end()
            ->scalarNode('subject_access')->info('Service id of a SubjectAccessInterface: who may link a document to a host record, and the record labels (default: all links allowed, "type #id").')->defaultNull()->end()
            ->scalarNode('actor_resolver')->info('Service id of an ActorResolverInterface (default: the signed-in user identifier).')->defaultNull()->end()
            ->scalarNode('party_resolver')->info('Service id of a PartyResolverInterface that matches document parties to host records (default: no match).')->defaultNull()->end()
            ->arrayNode('doctrine')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('entity_manager')->info('Entity manager whose connection holds the tables (null: the default one).')->defaultNull()->end()
                    ->scalarNode('table_prefix')
                        ->defaultValue('nowo_')
                        ->validate()
                            ->ifTrue(static fn (mixed $p): bool => !is_string($p) || ($p !== '' && preg_match('/\A[a-z][a-z0-9_]{0,15}\z/D', $p) !== 1))
                            ->thenInvalid('nowo_document_extract_kit.doctrine.table_prefix must match [a-z][a-z0-9_]{0,15} or be empty; got %s.')
                        ->end()
                    ->end()
                    ->integerNode('max_replays')->info('Attempts of a write unit after a lock conflict.')->min(1)->max(10)->defaultValue(3)->end()
                ->end()
            ->end()
            ->arrayNode('intake')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('max_bytes')->info('Largest upload in bytes (runtime setting max_bytes; 1 KiB..100 MiB).')->defaultValue(20971520)->end()
                    ->scalarNode('max_pages')->info('Most pages of a document (runtime setting max_pages; 1..500).')->defaultValue(20)->end()
                    ->integerNode('max_subjects')->info('Most host records linked to one document.')->min(1)->max(50)->defaultValue(10)->end()
                    ->booleanNode('reuse_duplicates')->info('Return the earlier extraction for a same-file upload by the same uploader for the same records (else a new one marked as a duplicate).')->defaultFalse()->end()
                ->end()
            ->end()
            ->arrayNode('storage')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('directory')->info('Private directory of the source files (env-only; outside the web root).')->defaultValue('%kernel.project_dir%/var/document-extract')->cannotBeEmpty()->end()
                    ->scalarNode('service')->info('Service id of a SourceFileStoreInterface instead of the directory.')->defaultNull()->end()
                    ->scalarNode('payload_cipher')->info('Service id of a PayloadCipherInterface: encrypt the extracted data at rest (the line and movement tables are then not written).')->defaultNull()->end()
                ->end()
            ->end()
            ->arrayNode('party_keys')
                ->info('Keyed search keys (HMAC-SHA256) of party tax ids, IBANs and e-mails for data-subject requests. Off: no keys are stored and party search is refused.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')->defaultFalse()->end()
                    ->scalarNode('secret')->info('Env-only secret of at least 32 bytes (e.g. %env(DOCUMENT_EXTRACT_PARTY_KEY_SECRET)%); required when enabled.')->defaultNull()->end()
                    ->scalarNode('key_id')->info('Id stored with every key (rotation).')->defaultValue('k1')
                        ->validate()
                            ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('/\A[A-Za-z0-9_.-]{1,16}\z/D', $v) !== 1)
                            ->thenInvalid('nowo_document_extract_kit.party_keys.key_id must be 1..16 characters of [A-Za-z0-9_.-]; got %s.')
                        ->end()
                    ->end()
                    ->arrayNode('previous')
                        ->info('Earlier secrets (key id => env-only secret), searched but never written, until the documents keyed with them are gone.')
                        ->useAttributeAsKey('key_id')
                        ->scalarPrototype()->end()
                    ->end()
                ->end()
                ->validate()
                    ->ifTrue(static fn (mixed $v): bool => is_array($v) && ($v['enabled'] ?? false) === true && (!is_string($v['secret'] ?? null) || $v['secret'] === ''))
                    ->thenInvalid('nowo_document_extract_kit.party_keys.secret is required when party_keys.enabled is true.')
                ->end()
                // Literal values are checked at container build; an %env()% placeholder is longer than the minimum here
                // and is checked when the container first builds the service (PartyKeys), never at the first write.
                ->validate()
                    ->ifTrue(static fn (mixed $v): bool => is_array($v) && is_array($v['previous'] ?? null) && is_string($v['key_id'] ?? null) && isset($v['previous'][$v['key_id']]))
                    ->thenInvalid('nowo_document_extract_kit.party_keys.previous must not reuse the current party_keys.key_id.')
                ->end()
                ->validate()
                    ->ifTrue(static fn (mixed $v): bool => is_array($v) && ($v['enabled'] ?? false) === true && self::shortPartySecret($v))
                    ->thenInvalid('nowo_document_extract_kit.party_keys.secret and every party_keys.previous secret must be at least ' . PartyKeys::MIN_SECRET . ' bytes.')
                ->end()
            ->end()
            ->arrayNode('scanner')
                ->info('Malware scan of every upload (mandatory: an upload without a clean verdict is refused).')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('service')->info('Service id of a MalwareScannerInterface instead of clamd.')->defaultNull()->end()
                    ->arrayNode('clamd')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->scalarNode('dsn')
                                ->info('clamd socket (env-only): unix:///path/clamd.ctl or tcp://host:3310.')
                                ->defaultValue('unix:///run/clamav/clamd.ctl')
                                ->validate()
                                    ->ifTrue(static fn (mixed $d): bool => !is_string($d) || (!self::fromEnv($d) && !ClamdScanner::allows($d)))
                                    ->thenInvalid('nowo_document_extract_kit.scanner.clamd.dsn must start with unix:// or tcp:// and be a valid address; got %s.')
                                ->end()
                            ->end()
                            ->floatNode('connect_timeout')->min(0.1)->max(60)->defaultValue(5.0)->end()
                            ->integerNode('read_timeout')->min(1)->max(600)->defaultValue(60)->end()
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $c): bool => $c['dsn'] === '')
                            ->thenInvalid('nowo_document_extract_kit.scanner.clamd.dsn must start with unix:// or tcp://; it is empty.')
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('retention')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('days')->info('Days a source file is kept after the review decision or the failure (runtime setting retention_days; 1..3650).')->defaultValue(90)->end()
                    ->scalarNode('pending_days')->info('Days an extraction may wait for review; then its source file and data are purged and it ends failed (review_expired) (runtime setting pending_retention_days; 1..3650).')->defaultValue(180)->end()
                    ->arrayNode('data_days')
                        ->info('Days the extracted data is kept after the decision, by final status (0 = kept); a tombstone row stays.')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->integerNode('approved')->min(0)->max(36500)->defaultValue(0)->end()
                            ->integerNode('rejected')->min(0)->max(36500)->defaultValue(90)->end()
                            ->integerNode('failed')->min(0)->max(36500)->defaultValue(90)->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('routing')
                ->addDefaultsIfNotSet()
                ->children()
                    ->enumNode('prefer')->info('After the parsers: free local OCR first and an allowed remote engine only below accept_confidence (local), or the remote engine first (remote).')->values(['remote', 'local'])->defaultValue('local')->end()
                    ->floatNode('accept_confidence')->info('The cascade stops at the first candidate without errors at or above this confidence.')->min(0.0)->max(1.0)->defaultValue(0.85)->end()
                    ->integerNode('max_attempts')->min(1)->max(10)->defaultValue(3)->end()
                    ->integerNode('retry_delay')->info('Seconds before a transient failure is retried (Messenger).')->min(1)->max(86400)->defaultValue(300)->end()
                    ->integerNode('processing_lease')->info('Seconds a claimed document belongs to its worker before maintenance re-queues it; at least the sum of the engine timeouts (checked).')->min(60)->max(86400)->defaultValue(1800)->end()
                ->end()
            ->end()
            ->arrayNode('export')
                ->addDefaultsIfNotSet()
                ->children()
                    ->enumNode('csv_delimiter')->values([',', ';', '|', 'tab'])->defaultValue(',')->end()
                    ->enumNode('csv_decimal')->values(['.', ','])->defaultValue('.')->end()
                    ->booleanNode('csv_bom')->info('Write a UTF-8 byte-order mark (spreadsheet programs).')->defaultFalse()->end()
                    ->integerNode('max_documents')->min(1)->max(1000000)->defaultValue(10000)->end()
                    ->booleanNode('include_address')->info('Add the supply address column to utility bill CSV exports (personal data, off by default: Q-DX2-12). The JSON payload always keeps it.')->defaultFalse()->end()
                ->end()
            ->end()
            ->arrayNode('messenger')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')->info('Process documents through Messenger (route Nowo\DocumentExtractKitBundle\Bridge\Messenger\ProcessExtraction to an async transport); else in the uploading request.')->defaultFalse()->end()
                    ->scalarNode('bus')->defaultValue('messenger.default_bus')->end()
                    ->scalarNode('transport')->info('Transport the messages go to (null: the host\'s messenger routing).')->defaultNull()->end()
                ->end()
            ->end()
            ->arrayNode('audit')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('auditkit')->info('Write audit entries to the audit bundle\'s action log when its recorder exists.')->defaultTrue()->end()
                    ->scalarNode('sink')->info('Service id of a DocumentExtractAuditSinkInterface instead.')->defaultNull()->end()
                    ->enumNode('log_level')->values(['debug', 'info', 'notice', 'warning'])->defaultValue('notice')->end()
                ->end()
            ->end();
    }

    /**
     * `engines`.
     */
    private static function engines(NodeBuilder $children): void
    {
        $children
            ->arrayNode('engines')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('work_dir')->info('Private work directory of the engines: created 0700, refused when not owned by the process user or open to group/others (null: a fresh 0700 directory per call in the system temporary directory).')->defaultNull()->end()
                    ->integerNode('memory_limit')
                        ->info('Address-space limit of every external program in bytes, through prlimit when it is executable (0: none).')
                        ->defaultValue(1073741824)
                        ->validate()
                            ->ifTrue(static fn (int $bytes): bool => $bytes !== 0 && $bytes < 67108864)
                            ->thenInvalid('nowo_document_extract_kit.engines.memory_limit must be 0 or at least 67108864 (64 MiB); got %s.')
                        ->end()
                    ->end()
                    ->scalarNode('prlimit')->info('prlimit (util-linux), applies memory_limit (env-only).')->defaultValue('/usr/bin/prlimit')->end()
                    ->arrayNode('disabled')->info('Engine names switched off.')->scalarPrototype()->end()->defaultValue([])->end()
                    ->arrayNode('pdf_info')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->scalarNode('binary')->info('pdfinfo (poppler-utils; env-only): counts PDF pages at intake and reads page sizes before OCR. Without it PDFs are refused.')->defaultValue('/usr/bin/pdfinfo')->end()
                            ->floatNode('timeout')->min(1)->max(600)->defaultValue(10.0)->end()
                            ->floatNode('idle_timeout')->min(1)->max(600)->defaultValue(10.0)->end()
                        ->end()
                    ->end()
                    ->arrayNode('pdf_pages')
                        ->info('Cuts a PDF to the pages pdfinfo counted before any remote call (poppler-utils; env-only paths). Without them no PDF reaches a remote engine.')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->scalarNode('pdfseparate')->defaultValue('/usr/bin/pdfseparate')->end()
                            ->scalarNode('pdfunite')->defaultValue('/usr/bin/pdfunite')->end()
                            ->floatNode('timeout')->min(1)->max(600)->defaultValue(30.0)->end()
                            ->floatNode('idle_timeout')->min(1)->max(600)->defaultValue(30.0)->end()
                            ->integerNode('max_bytes')->info('Largest copy sent to a remote engine, bytes (null: intake.max_bytes; the smaller of the two applies). Pages sharing a resource each carry a copy of it.')->defaultNull()->min(1024)->max(104857600)->end()
                        ->end()
                    ->end()
                    ->arrayNode('pdf_text')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->scalarNode('binary')->info('pdftotext (poppler-utils; env-only).')->defaultValue('/usr/bin/pdftotext')->end()
                            ->floatNode('timeout')->min(1)->max(600)->defaultValue(30.0)->end()
                            ->floatNode('idle_timeout')->min(1)->max(600)->defaultValue(15.0)->end()
                        ->end()
                    ->end()
                    ->arrayNode('tesseract')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->scalarNode('binary')->info('tesseract (env-only).')->defaultValue('/usr/bin/tesseract')->end()
                            ->scalarNode('pdftoppm')->info('pdftoppm, renders PDF pages for OCR (env-only).')->defaultValue('/usr/bin/pdftoppm')->end()
                            ->scalarNode('languages')
                                ->defaultValue('spa+eng')
                                ->validate()
                                    ->ifTrue(static fn (mixed $l): bool => !is_string($l) || preg_match('/\A[a-z_]{3,16}(\+[a-z_]{3,16}){0,5}\z/D', $l) !== 1)
                                    ->thenInvalid('nowo_document_extract_kit.engines.tesseract.languages must look like "spa+eng"; got %s.')
                                ->end()
                            ->end()
                            ->floatNode('timeout')->min(1)->max(600)->defaultValue(60.0)->end()
                            ->floatNode('idle_timeout')->min(1)->max(600)->defaultValue(30.0)->end()
                            ->integerNode('max_pages')->min(1)->max(100)->defaultValue(10)->end()
                            ->integerNode('dpi')->info('Highest render resolution of PDF pages; lowered to fit max_megapixels.')->min(72)->max(600)->defaultValue(300)->end()
                            ->integerNode('max_megapixels')->info('Largest image or rendered PDF page OCR reads, in millions of pixels.')->min(1)->max(200)->defaultValue(40)->end()
                        ->end()
                    ->end()
                    ->arrayNode('csv')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->arrayNode('mappings')
                                ->info('Bank CSV exports of movements, by name: the header line that identifies the file and the column of each field.')
                                ->useAttributeAsKey('name')
                                ->arrayPrototype()
                                    ->children()
                                        ->scalarNode('header')->isRequired()->cannotBeEmpty()->end()
                                        ->scalarNode('delimiter')->defaultValue(',')->end()
                                        ->scalarNode('decimal')->defaultValue('.')->end()
                                        ->scalarNode('thousands')->defaultValue('')->end()
                                        ->scalarNode('date_format')->defaultValue('Y-m-d')->end()
                                        ->scalarNode('currency')->defaultNull()->end()
                                        ->scalarNode('iban')->defaultNull()->end()
                                        ->arrayNode('columns')
                                            ->info('Field => 0-based column: ' . implode(', ', CsvMapping::FIELDS) . '.')
                                            ->useAttributeAsKey('field')
                                            ->integerPrototype()->min(0)->max(255)->end()
                                        ->end()
                                    ->end()
                                ->end()
                                ->defaultValue([])
                            ->end()
                        ->end()
                    ->end()
                    ->arrayNode('anthropic')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->booleanNode('enabled')->info('Register the Claude engine (needs anthropic-ai/sdk). It runs only when remote.enabled, the tenant opted in and the budget allows.')->defaultFalse()->end()
                            ->scalarNode('api_key')->info('API key (secret; runtime setting anthropic_api_key may serve it from encrypted storage).')->defaultNull()->end()
                            ->scalarNode('model')->info('Model id (runtime setting anthropic_model).')->defaultValue(Settings::DEFAULT_MODEL)->end()
                            ->scalarNode('base_url')
                                ->info('API base URL (env-only, https).')
                                ->defaultValue('https://api.anthropic.com')
                                ->validate()
                                    ->ifTrue(static fn (mixed $u): bool => !is_string($u) || (!self::fromEnv($u) && !AnthropicClientFactory::allows($u)))
                                    ->thenInvalid('nowo_document_extract_kit.engines.anthropic.base_url must be an https URL; got %s.')
                                ->end()
                            ->end()
                            ->integerNode('max_tokens')->min(1024)->max(64000)->defaultValue(16000)->end()
                            ->floatNode('timeout')->info('Total seconds of one API request.')->min(5)->max(600)->defaultValue(120.0)->end()
                            ->floatNode('connect_timeout')->info('No effect since 0.2.2 (accepted for compatibility): the supported HttpClient versions have no common connect timeout; timeout bounds the whole call.')->min(1)->max(60)->defaultValue(10.0)->end()
                            ->scalarNode('region')->info('Data region stated to administrators (per your agreement with the provider).')->defaultNull()->end()
                            ->scalarNode('retention')->info('Data retention stated to administrators (per your agreement with the provider).')->defaultNull()->end()
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $c): bool => $c['enabled'] === true && $c['base_url'] === '')
                            ->thenInvalid('nowo_document_extract_kit.engines.anthropic.enabled needs base_url.')
                        ->end()
                    ->end()
                    ->arrayNode('openai_compatible')
                        ->info('Local vision model behind an OpenAI-compatible endpoint (kind remote: kill switch, tenant opt-in, page cap and budget apply).')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->booleanNode('enabled')->info('Register the engine (needs symfony/http-client and nowo-tech/outbound-url-guard-bundle).')->defaultFalse()->end()
                            ->scalarNode('base_url')
                                ->info('Endpoint base URL (env-only); the bundle calls {base_url}/chat/completions. https unless allow_http.')
                                ->defaultNull()
                                ->validate()
                                    ->ifTrue(static fn (mixed $u): bool => $u !== null && (!is_string($u) || (!self::fromEnv($u) && !OpenAiCompatibleClient::allows($u))))
                                    ->thenInvalid('nowo_document_extract_kit.engines.openai_compatible.base_url must be an http(s) URL without user info, query or fragment.')
                                ->end()
                            ->end()
                            ->booleanNode('allow_private')->info('Allow private and loopback addresses (env-only); cloud metadata is always refused.')->defaultFalse()->end()
                            ->booleanNode('allow_http')->info('Allow plain http (env-only); only together with allow_private.')->defaultFalse()->end()
                            ->scalarNode('api_key')
                                ->info('API key (secret): an %env()% placeholder or null; runtime setting openai_compatible_api_key may serve it from encrypted storage.')
                                ->defaultNull()
                                ->validate()
                                    ->ifTrue(static fn (mixed $k): bool => $k !== null && $k !== '' && (!is_string($k) || !str_starts_with($k, '%env(') || !str_ends_with($k, ')%')))
                                    ->thenInvalid('nowo_document_extract_kit.engines.openai_compatible.api_key must be an %%env()%% placeholder (or use the runtime setting openai_compatible_api_key): a key written in the configuration would show in config dumps.')
                                ->end()
                            ->end()
                            ->scalarNode('model')->info('Model id (runtime setting openai_compatible_model); required.')->defaultNull()->end()
                            ->enumNode('structured_output')->info('json_schema (strict schema) or json_object (schema in the instructions).')->values(['json_schema', 'json_object'])->defaultValue('json_schema')->end()
                            ->booleanNode('count_in_budget')->info('false: a free local model, the budget guard is skipped (the engine reports meteredByHost).')->defaultTrue()->end()
                            ->integerNode('max_pages')->info('Most PDF pages rendered and sent; longer PDFs are not sent to this engine.')->min(1)->max(50)->defaultValue(10)->end()
                            ->integerNode('max_tokens')->min(256)->max(64000)->defaultValue(8000)->end()
                            ->floatNode('timeout')->info('Total seconds of one request.')->min(5)->max(600)->defaultValue(180.0)->end()
                            ->integerNode('max_response_bytes')->min(65536)->max(33554432)->defaultValue(4194304)->end()
                            ->scalarNode('region')->info('Data region stated to administrators (where the endpoint runs).')->defaultNull()->end()
                            ->scalarNode('retention')->info('Data retention stated to administrators (what the endpoint keeps).')->defaultNull()->end()
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $c): bool => $c['allow_http'] === true && $c['allow_private'] !== true)
                            ->thenInvalid('nowo_document_extract_kit.engines.openai_compatible.allow_http needs allow_private: plain http is allowed only to private addresses.')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $c): bool => $c['enabled'] === true && ($c['base_url'] === null || $c['base_url'] === ''))
                            ->thenInvalid('nowo_document_extract_kit.engines.openai_compatible.enabled needs base_url.')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $c): bool => is_string($c['base_url']) && !self::fromEnv($c['base_url']) && str_starts_with($c['base_url'], 'http://') && $c['allow_http'] !== true)
                            ->thenInvalid('nowo_document_extract_kit.engines.openai_compatible.base_url is plain http: set allow_http and allow_private (private addresses only), or use https.')
                        ->end()
                    ->end()
                    ->arrayNode('norma43')
                        ->info('Norma 43 files with several accounts (Q-DX2-6).')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->booleanNode('split_accounts')->info('One extraction per account (siblings of the uploaded one); false: the first account only, with the warning ACCOUNTS_IGNORED.')->defaultTrue()->end()
                            ->integerNode('max_accounts')->info('Most accounts of one file; a file with more fails (too_many_accounts).')->min(1)->max(200)->defaultValue(20)->end()
                        ->end()
                    ->end()
                    ->arrayNode('heic')
                        ->info('HEIC / HEIF conversion to PNG before OCR with the external libheif programs under prlimit (Q-DX2-10); off: HEIC uploads are refused (converter).')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->booleanNode('enabled')->info('Take HEIC / HEIF uploads in and convert them before the engines (needs heif-info, heif-convert and prlimit, or a converter service).')->defaultFalse()->end()
                            ->scalarNode('heif_info')->info('heif-info (libheif; env-only): reads the image size from the container, nothing decoded.')->defaultValue('/usr/bin/heif-info')->end()
                            ->scalarNode('heif_convert')->info('heif-convert (libheif; env-only): decodes the primary image to PNG.')->defaultValue('/usr/bin/heif-convert')->end()
                            ->scalarNode('converter')->info('Service id of an ImageConverterInterface instead of the libheif programs.')->defaultNull()->end()
                            ->floatNode('timeout')->info('Wall-clock seconds of each program.')->min(1)->max(600)->defaultValue(30.0)->end()
                            ->integerNode('cpu_seconds')->info('CPU-time cap of each program (prlimit --cpu).')->min(1)->max(600)->defaultValue(30)->end()
                            ->integerNode('memory_limit')->info('Address-space cap of each program, bytes (prlimit --as; 64 MiB..8 GiB).')->min(67108864)->max(8589934592)->defaultValue(1073741824)->end()
                            ->integerNode('max_bytes')->info('Largest HEIC / HEIF file converted, bytes.')->min(1024)->max(104857600)->defaultValue(52428800)->end()
                            ->scalarNode('min_libheif')
                                ->info('Lowest libheif version allowed (older: the converter is unavailable and engines --check fails); null: no minimum (a distribution backport, at the host\'s own risk).')
                                ->defaultValue(self::MIN_LIBHEIF)
                                ->validate()
                                    ->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_string($v) || preg_match('/\A\d{1,3}\.\d{1,3}\.\d{1,4}\z/D', $v) !== 1))
                                    ->thenInvalid('nowo_document_extract_kit.engines.heic.min_libheif must be a version such as 1.22.0, or null.')
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * `auto_approval` (Q-DX2-7 / Q-DX2-8).
     */
    private static function autoApproval(NodeBuilder $children): void
    {
        $children
            ->arrayNode('auto_approval')
                ->info('Fenced automatic approval of extractions without issues above a confidence threshold, per tenant and document type (off by default).')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')->info('Switch of the auto-approval (configuration only, never the database; accepts %env(bool:…)%).')->defaultFalse()->end()
                    ->arrayNode('tenants')->info('Tenants that opted in (default tenant policy; a tenant_policy service answers autoApproval() instead).')->scalarPrototype()->end()->defaultValue([])->end()
                    ->arrayNode('document_types')->info('Document types that may be approved automatically (empty: none).')->scalarPrototype()->end()->defaultValue([])->end()
                    ->arrayNode('engines')
                        ->info('Engines whose results may be approved automatically (default: the bank-file parsers; OCR and model engines only when listed).')
                        ->scalarPrototype()->end()
                        ->defaultValue(AutoApproval::DEFAULT_ENGINES)
                    ->end()
                    ->floatNode('min_confidence')->info('Lowest read confidence (mean over filled fields, an empty material field counting as 0, and any empty material field refusing as material_missing; 0.90..1); a settings_provider implementing AutoApprovalSettingsInterface answers it per tenant.')->min(Settings::AUTO_APPROVAL_FLOOR)->max(1.0)->defaultValue(Settings::DEFAULT_AUTO_APPROVAL)->end()
                    ->scalarNode('max_total')
                        ->info('Largest total, amount or sum of movement amounts approved automatically (a decimal string such as 5000.00); null: no ceiling.')
                        ->defaultNull()
                        ->validate()
                            ->ifTrue(static fn (mixed $v): bool => $v !== null && (!is_string($v) || preg_match('/\A\d{1,12}(?:\.\d{1,4})?\z/D', $v) !== 1))
                            ->thenInvalid('nowo_document_extract_kit.auto_approval.max_total must be a decimal string such as "5000.00", or null.')
                        ->end()
                    ->end()
                    ->scalarNode('actor')
                        ->info('Reviewer id stored on automatic decisions.')
                        ->defaultValue(AutoApproval::DEFAULT_ACTOR)
                        ->validate()
                            ->ifTrue(static fn (mixed $v): bool => !is_string($v) || preg_match('/\A[a-z][a-z0-9_.:-]{2,63}\z/D', $v) !== 1)
                            ->thenInvalid('nowo_document_extract_kit.auto_approval.actor must be a short id such as system:auto-approval.')
                        ->end()
                    ->end()
                    ->integerNode('reopen_hours')->info('Hours an automatic approval may be reopened (0: never).')->min(0)->max(AutoApproval::MAX_REOPEN_HOURS)->defaultValue(72)->end()
                ->end()
            ->end();
    }

    /**
     * `three_way_match` (0.2.1, slice S8).
     */
    private static function threeWayMatch(NodeBuilder $children): void
    {
        $decimal = static fn (mixed $v): bool => !is_string($v) || preg_match('/\A\d{1,9}(?:\.\d{1,4})?\z/D', $v) !== 1;
        $children
            ->arrayNode('three_way_match')
                ->info('Proposals linking invoices, purchase orders and delivery notes of the same purchase order, for a reviewer to confirm or reject (off by default). Never approves anything.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')->info('Switch of the three-way match.')->defaultFalse()->end()
                    ->scalarNode('price_tolerance')
                        ->info('Largest difference between an invoiced and an ordered unit price that is not a price_mismatch (a decimal string).')
                        ->defaultValue('0.01')
                        ->validate()->ifTrue($decimal)->thenInvalid('nowo_document_extract_kit.three_way_match.price_tolerance must be a decimal string such as "0.01".')->end()
                    ->end()
                    ->scalarNode('quantity_tolerance')
                        ->info('Largest quantity difference (invoiced against delivered, delivered against ordered) that is not a quantity_mismatch (a decimal string).')
                        ->defaultValue('0')
                        ->validate()->ifTrue($decimal)->thenInvalid('nowo_document_extract_kit.three_way_match.quantity_tolerance must be a decimal string such as "0" or "0.5".')->end()
                    ->end()
                    ->integerNode('max_group')->info('Most documents of one purchase order compared with each other (oldest first).')->min(2)->max(ThreeWayMatcher::MAX_GROUP)->defaultValue(ThreeWayMatcher::DEFAULT_MAX_GROUP)->end()
                    ->integerNode('max_lines')->info('Most lines of a document compared line by line; a pair with a longer document gets the single issue too_many_lines.')->min(1)->max(ThreeWayMatcher::MAX_LINES)->defaultValue(ThreeWayMatcher::DEFAULT_MAX_LINES)->end()
                    ->scalarNode('key_secret')->info('Env-only secret of at least 32 bytes keying the stored order keys (e.g. %env(DOCUMENT_EXTRACT_ORDER_KEY_SECRET)%); required when enabled.')->defaultNull()->end()
                ->end()
                ->validate()
                    ->ifTrue(static fn (mixed $v): bool => is_array($v) && ($v['enabled'] ?? false) === true && (!is_string($v['key_secret'] ?? null) || $v['key_secret'] === ''))
                    ->thenInvalid('nowo_document_extract_kit.three_way_match.key_secret is required when three_way_match.enabled is true.')
                ->end()
                // Literal values are checked here; an %env()% placeholder is checked when the container builds the matcher.
                ->validate()
                    ->ifTrue(static fn (mixed $v): bool => is_array($v) && ($v['enabled'] ?? false) === true && is_string($v['key_secret'] ?? null) && !str_contains($v['key_secret'], '%env(') && strlen($v['key_secret']) < ThreeWayMatcher::MIN_SECRET)
                    ->thenInvalid('nowo_document_extract_kit.three_way_match.key_secret must be at least ' . ThreeWayMatcher::MIN_SECRET . ' bytes.')
                ->end()
            ->end();
    }

    /**
     * `remote`.
     */
    private static function remote(NodeBuilder $children): void
    {
        $children
            ->arrayNode('remote')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('enabled')->info('Global kill switch of every remote engine (env-only; default off). Accepts %env(bool:…)%.')->defaultFalse()->end()
                    ->arrayNode('tenants')->info('Tenants that opted in to remote engines (default policy).')->scalarPrototype()->end()->defaultValue([])->end()
                    ->scalarNode('tenant_policy')->info('Service id of a TenantPolicyInterface instead of the list.')->defaultNull()->end()
                    ->scalarNode('budget_guard')->info('Service id of an ExtractionBudgetGuardInterface instead of the daily caps.')->defaultNull()->end()
                    ->scalarNode('daily_calls')->info('Remote calls per tenant and day (runtime setting remote_daily_calls; 0 = none).')->defaultValue(0)->end()
                    ->scalarNode('daily_pages')->info('Pages per tenant and day sent to remote engines (runtime setting remote_daily_pages).')->defaultValue(0)->end()
                    ->integerNode('max_pages')->info('Most pages of a document sent to a remote engine.')->min(1)->max(100)->defaultValue(20)->end()
                ->end()
            ->end();
    }

    /**
     * `security`.
     */
    private static function security(NodeBuilder $children): void
    {
        $children
            ->arrayNode('security')
                ->addDefaultsIfNotSet()
                ->children()
                    ->arrayNode('access_roles')->info('Roles that may use the pages (any one).')->scalarPrototype()->end()->defaultValue(self::ADMIN)->end()
                    ->arrayNode('review_roles')->info('Roles that may also review and export (any one).')->scalarPrototype()->end()->defaultValue(self::ADMIN)->end()
                    ->scalarNode('access_checker')->info('Service id of an AccessCheckerInterface, or allow_all (demos, with allow_unauthenticated).')->defaultNull()->end()
                    ->booleanNode('allow_unauthenticated')->info('Let anonymous visitors in (demos only).')->defaultFalse()->end()
                ->end()
            ->end();
    }

    /**
     * `ui`.
     */
    private static function ui(NodeBuilder $children): void
    {
        $children
            ->arrayNode('ui')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')->info('Register the review pages (needs SecurityBundle, Twig, symfony/form + validator, UiKit and FormKit).')->defaultFalse()->end()
                    ->scalarNode('path_prefix')
                        ->defaultValue('/document-extract')
                        ->validate()
                            ->ifTrue(static fn (mixed $p): bool => !is_string($p) || preg_match('#\A/[A-Za-z0-9_\-./]*\z#D', $p) !== 1 || str_contains($p, '//') || str_contains($p, '{'))
                            ->thenInvalid('nowo_document_extract_kit.ui.path_prefix must be an absolute path without placeholders; got %s.')
                        ->end()
                    ->end()
                    ->scalarNode('layout')->info('Base layout the pages extend (null: nowo_ui_kit.layouts.admin).')->defaultNull()->end()
                    ->integerNode('per_page')->min(5)->max(200)->defaultValue(25)->end()
                    ->booleanNode('breadcrumbs')->defaultTrue()->end()
                ->end()
            ->end();
    }

    /**
     * `api` (REST API, 0.2.0).
     */
    private static function api(NodeBuilder $children): void
    {
        $children
            ->arrayNode('api')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')->info('Register the REST API under <path_prefix>/document-extract/v1 (import the routes with type nowo_document_extract_kit_api; needs SecurityBundle).')->defaultFalse()->end()
                    ->scalarNode('path_prefix')
                        ->info('Host API prefix (also the container parameter nowo_document_extract_kit.api_prefix, for security.yaml).')
                        ->defaultValue('/api')
                        ->validate()
                            ->ifTrue(static fn (mixed $p): bool => !is_string($p) || preg_match('#\A/[A-Za-z0-9_\-./]*\z#D', $p) !== 1 || str_contains($p, '//') || str_contains($p, '{'))
                            ->thenInvalid('nowo_document_extract_kit.api.path_prefix must be an absolute path without placeholders; got %s.')
                        ->end()
                    ->end()
                    ->booleanNode('require_authorization_header')->info('Answer 401 to a request without an Authorization header, so a cross-site form cannot ride a session cookie.')->defaultTrue()->end()
                    ->arrayNode('allowed_auth_schemes')
                        ->info('Schemes the Authorization header may use; any other answers 401. Never add Basic, Digest or Negotiate: browsers send them on cross-site forms.')
                        ->requiresAtLeastOneElement()
                        ->defaultValue(['Bearer'])
                        ->scalarPrototype()
                            ->validate()
                                ->ifTrue(static fn (mixed $s): bool => !is_string($s) || preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]{1,64}\z/D', $s) !== 1)
                                ->thenInvalid('nowo_document_extract_kit.api.allowed_auth_schemes must list HTTP authentication scheme names such as Bearer; got %s.')
                            ->end()
                        ->end()
                    ->end()
                    ->scalarNode('rate_limiter')->info('Service id of a host RateLimiterFactory (symfony/rate-limiter); key: tenant + actor; null: no limit.')->defaultNull()->end()
                    ->integerNode('per_page')->info('Default and largest page of the list endpoint.')->min(1)->max(200)->defaultValue(50)->end()
                ->end()
            ->end();
    }

    /**
     * Whether the current or a previous party-key secret is shorter than {@see PartyKeys::MIN_SECRET} bytes.
     *
     * @param array<mixed> $keys the `party_keys` node
     */
    private static function shortPartySecret(array $keys): bool
    {
        foreach ([$keys['secret'] ?? null, ...(is_array($keys['previous'] ?? null) ? $keys['previous'] : [])] as $secret) {
            if (!is_string($secret) || (!str_contains($secret, '%env(') && strlen($secret) < PartyKeys::MIN_SECRET)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a base URL or DSN holds an environment variable, so its value is only known at run time and is checked
     * there. Symfony shows this rule the `%env()%` text, its internal placeholder, or an empty string standing for the
     * value; a literal empty value is refused by a rule on the parent node, which sees the placeholder instead.
     */
    private static function fromEnv(string $value): bool
    {
        return $value === '' || str_contains($value, '%env(') || preg_match('/env_[0-9a-f]{16}_\w+_[0-9a-f]{32}/', $value) === 1;
    }
}
