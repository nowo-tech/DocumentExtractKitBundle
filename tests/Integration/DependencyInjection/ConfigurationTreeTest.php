<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\DependencyInjection;

use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

use function str_repeat;

/**
 * The strict configuration tree: defaults, unknown keys, ranges and cross-field rules.
 */
#[CoversClass(ConfigurationTree::class)]
final class ConfigurationTreeTest extends TestCase
{
    #[Test]
    public function theDefaultsAreSafe(): void
    {
        $config = self::process([]);

        self::assertSame(['default' => 'default', 'resolver' => null, 'required' => null], $config['tenant']);
        self::assertSame('nowo_', self::at($config, 'doctrine', 'table_prefix'));
        self::assertFalse(self::at($config, 'remote', 'enabled'));
        self::assertFalse(self::at($config, 'engines', 'anthropic', 'enabled'));
        self::assertFalse(self::at($config, 'ui', 'enabled'));
        self::assertSame('/document-extract', self::at($config, 'ui', 'path_prefix'));
        self::assertSame(['ROLE_ADMIN'], self::at($config, 'security', 'access_roles'));
        self::assertSame(1800, self::at($config, 'routing', 'processing_lease'));
        self::assertSame('env', self::at($config, 'runtime', 'max_pages', 'source'));
        self::assertSame('document_extract.anthropic_api_key', self::at($config, 'runtime', 'anthropic_api_key', 'key'));
        self::assertSame([], self::at($config, 'engines', 'csv', 'mappings'));
        self::assertSame(['enabled' => false, 'path_prefix' => '/api', 'require_authorization_header' => true, 'allowed_auth_schemes' => ['Bearer'], 'rate_limiter' => null, 'per_page' => 50], $config['api']);
        self::assertSame(['enabled' => false, 'tenants' => [], 'document_types' => [], 'engines' => ['norma43', 'camt053', 'ofx', 'csv_mapping'], 'min_confidence' => 0.98, 'max_total' => null, 'actor' => 'system:auto-approval', 'reopen_hours' => 72], $config['auto_approval']);
        self::assertSame(['enabled' => false, 'price_tolerance' => '0.01', 'quantity_tolerance' => '0', 'max_group' => 20, 'max_lines' => 200, 'key_secret' => null], $config['three_way_match'], 'off by default');
        self::assertFalse(self::at($config, 'engines', 'heic', 'enabled'));
        self::assertSame(['1.22.0', 30.0, 30, 1073741824, 52428800, null], [self::at($config, 'engines', 'heic', 'min_libheif'), self::at($config, 'engines', 'heic', 'timeout'), self::at($config, 'engines', 'heic', 'cpu_seconds'), self::at($config, 'engines', 'heic', 'memory_limit'), self::at($config, 'engines', 'heic', 'max_bytes'), self::at($config, 'engines', 'heic', 'converter')]);
    }

    #[Test]
    public function autoApprovalAndHeicValuesAreKept(): void
    {
        $config = self::process([
            'engines'       => ['heic' => ['enabled' => true, 'min_libheif' => null]],
            'auto_approval' => ['enabled' => true, 'tenants' => ['acme'], 'document_types' => ['bank_statement'], 'min_confidence' => 0.9, 'max_total' => '5000.1234', 'actor' => 'bot:books', 'reopen_hours' => 0],
        ]);

        self::assertNull(self::at($config, 'engines', 'heic', 'min_libheif'));
        self::assertSame(['5000.1234', 'bot:books', 0, 0.9], [self::at($config, 'auto_approval', 'max_total'), self::at($config, 'auto_approval', 'actor'), self::at($config, 'auto_approval', 'reopen_hours'), self::at($config, 'auto_approval', 'min_confidence')]);
    }

    #[Test]
    public function validValuesAreKept(): void
    {
        $config = self::process([
            'doctrine' => ['table_prefix' => ''],
            'scanner'  => ['clamd' => ['dsn' => 'tcp://clamav:3310']],
            'engines'  => [
                'tesseract'    => ['languages' => 'spa+eng+cat'],
                'memory_limit' => 0,
                'anthropic'    => ['base_url' => 'https://proxy.example.com:8443/v1'],
                'csv'          => ['mappings' => ['bank' => ['header' => 'Date;Amount', 'columns' => ['date' => 0, 'amount' => 1]]]],
            ],
            'ui'       => ['path_prefix' => '/admin/documents'],
            'security' => ['access_checker' => 'allow_all', 'allow_unauthenticated' => true],
        ]);

        self::assertSame('', self::at($config, 'doctrine', 'table_prefix'));
        self::assertSame('tcp://clamav:3310', self::at($config, 'scanner', 'clamd', 'dsn'));
        self::assertSame(0, self::at($config, 'engines', 'memory_limit'));
        self::assertSame(300, self::at($config, 'engines', 'tesseract', 'dpi'));
        self::assertSame('/usr/bin/pdfinfo', self::at($config, 'engines', 'pdf_info', 'binary'));
        self::assertSame(['/usr/bin/pdfseparate', '/usr/bin/pdfunite', 30.0, null], [self::at($config, 'engines', 'pdf_pages', 'pdfseparate'), self::at($config, 'engines', 'pdf_pages', 'pdfunite'), self::at($config, 'engines', 'pdf_pages', 'timeout'), self::at($config, 'engines', 'pdf_pages', 'max_bytes')]);
        self::assertSame(['date' => 0, 'amount' => 1], self::at($config, 'engines', 'csv', 'mappings', 'bank', 'columns'));
        self::assertSame(',', self::at($config, 'engines', 'csv', 'mappings', 'bank', 'delimiter'));
        self::assertSame('/admin/documents', self::at($config, 'ui', 'path_prefix'));

        $ports = self::process(['engines' => ['anthropic' => ['base_url' => 'https://api.example.com:65535'], 'openai_compatible' => ['base_url' => 'https://models.example.net:65535/v1']]]);
        self::assertSame(['https://api.example.com:65535', 'https://models.example.net:65535/v1'], [self::at($ports, 'engines', 'anthropic', 'base_url'), self::at($ports, 'engines', 'openai_compatible', 'base_url')]);
    }

    #[Test]
    public function environmentPlaceholdersPassTheShapeChecks(): void
    {
        $config = self::process(['scanner' => ['clamd' => ['dsn' => '%env(CLAMD_DSN)%']], 'engines' => ['anthropic' => ['base_url' => '%env(ANTHROPIC_URL)%']]]);

        self::assertSame('%env(CLAMD_DSN)%', self::at($config, 'scanner', 'clamd', 'dsn'));

        $keys = self::process(['party_keys' => ['enabled' => true, 'secret' => '%env(K)%', 'previous' => ['k0' => '%env(K0)%']]]);
        self::assertSame('%env(K)%', self::at($keys, 'party_keys', 'secret'));
        $match = self::process(['three_way_match' => ['enabled' => true, 'key_secret' => '%env(K)%', 'max_group' => 50, 'max_lines' => 500]]);
        self::assertSame(['%env(K)%', 50, 500], [self::at($match, 'three_way_match', 'key_secret'), self::at($match, 'three_way_match', 'max_group'), self::at($match, 'three_way_match', 'max_lines')], 'an env secret is checked when the matcher is built');
        self::assertSame('short', self::at(self::process(['three_way_match' => ['key_secret' => 'short']]), 'three_way_match', 'key_secret'), 'not checked while off');
        $off = self::process(['party_keys' => ['enabled' => false, 'secret' => 'short']]);
        self::assertSame('short', self::at($off, 'party_keys', 'secret'), 'not checked while off');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalid(): iterable
    {
        yield 'auto-approval threshold below the floor' => [['auto_approval' => ['min_confidence' => 0.89]], 'min_confidence'];
        yield 'auto-approval threshold above 1' => [['auto_approval' => ['min_confidence' => 1.01]], 'min_confidence'];
        yield 'auto-approval ceiling with a comma' => [['auto_approval' => ['max_total' => '5,000']], 'max_total must be a decimal string'];
        yield 'auto-approval ceiling as a number' => [['auto_approval' => ['max_total' => 5000]], 'max_total must be a decimal string'];
        yield 'auto-approval negative ceiling' => [['auto_approval' => ['max_total' => '-1']], 'max_total must be a decimal string'];
        yield 'three-way price tolerance with a comma' => [['three_way_match' => ['price_tolerance' => '0,01']], 'price_tolerance must be a decimal string'];
        yield 'three-way quantity tolerance as a number' => [['three_way_match' => ['quantity_tolerance' => 1]], 'quantity_tolerance must be a decimal string'];
        yield 'three-way group of one' => [['three_way_match' => ['max_group' => 1]], 'max_group'];
        yield 'three-way group above 50' => [['three_way_match' => ['max_group' => 51]], 'max_group'];
        yield 'three-way no lines' => [['three_way_match' => ['max_lines' => 0]], 'max_lines'];
        yield 'three-way lines above 500' => [['three_way_match' => ['max_lines' => 501]], 'max_lines'];
        yield 'three-way on without a secret' => [['three_way_match' => ['enabled' => true]], 'key_secret is required when three_way_match.enabled'];
        yield 'three-way on with an empty secret' => [['three_way_match' => ['enabled' => true, 'key_secret' => '']], 'key_secret is required'];
        yield 'three-way short literal secret' => [['three_way_match' => ['enabled' => true, 'key_secret' => 'short']], 'key_secret must be at least 32 bytes'];
        yield 'auto-approval actor' => [['auto_approval' => ['actor' => 'System Bot']], 'actor must be a short id'];
        yield 'auto-approval actor type' => [['auto_approval' => ['actor' => 1]], 'actor must be a short id'];
        yield 'auto-approval reopen window' => [['auto_approval' => ['reopen_hours' => 721]], 'reopen_hours'];
        yield 'api auth scheme with a space' => [['api' => ['allowed_auth_schemes' => ['Bearer token']]], 'allowed_auth_schemes must list'];
        yield 'api auth scheme not a string' => [['api' => ['allowed_auth_schemes' => [['Bearer']]]], 'allowed_auth_schemes'];
        yield 'api auth schemes empty' => [['api' => ['allowed_auth_schemes' => []]], 'allowed_auth_schemes'];
        yield 'heic minimum version' => [['engines' => ['heic' => ['min_libheif' => 'latest']]], 'min_libheif must be a version'];
        yield 'heic timeout' => [['engines' => ['heic' => ['timeout' => 0]]], 'timeout'];
        yield 'heic memory' => [['engines' => ['heic' => ['memory_limit' => 1024]]], 'memory_limit'];
        yield 'heic size' => [['engines' => ['heic' => ['max_bytes' => 104857601]]], 'max_bytes'];
        yield 'norma43 max accounts low' => [['engines' => ['norma43' => ['max_accounts' => 0]]], 'max_accounts'];
        yield 'norma43 max accounts high' => [['engines' => ['norma43' => ['max_accounts' => 201]]], 'max_accounts'];
        yield 'prefix' => [['doctrine' => ['table_prefix' => 'Bad-Prefix']], 'table_prefix must match'];
        yield 'prefix type' => [['doctrine' => ['table_prefix' => 5]], 'table_prefix must match'];
        yield 'mapping' => [['doctrine' => ['mapping' => 'yaml']], 'mapping'];
        yield 'dsn' => [['scanner' => ['clamd' => ['dsn' => 'http://clamav']]], 'dsn must start with unix:// or tcp://'];
        yield 'dsn type' => [['scanner' => ['clamd' => ['dsn' => 1]]], 'dsn must start'];
        yield 'dsn empty' => [['scanner' => ['clamd' => ['dsn' => '']]], 'dsn must start with unix:// or tcp://; it is empty'];
        yield 'dsn port' => [['scanner' => ['clamd' => ['dsn' => 'tcp://clamav:65536']]], 'dsn must start with unix:// or tcp://'];
        yield 'base url port' => [['engines' => ['anthropic' => ['base_url' => 'https://api.example.com:65536']]], 'base_url must be an https URL'];
        yield 'local base url port' => [['engines' => ['openai_compatible' => ['base_url' => 'https://models.example.net:99999/v1']]], 'openai_compatible.base_url must be an http(s) URL'];
        yield 'languages' => [['engines' => ['tesseract' => ['languages' => 'spa eng']]], 'languages must look like'];
        yield 'languages type' => [['engines' => ['tesseract' => ['languages' => 1]]], 'languages must look like'];
        yield 'memory limit too small' => [['engines' => ['memory_limit' => 1048576]], 'memory_limit must be 0 or at least 67108864'];
        yield 'memory limit negative' => [['engines' => ['memory_limit' => -1]], 'memory_limit must be 0 or at least 67108864'];
        yield 'dpi' => [['engines' => ['tesseract' => ['dpi' => 1200]]], 'dpi'];
        yield 'megapixels' => [['engines' => ['tesseract' => ['max_megapixels' => 0]]], 'max_megapixels'];
        yield 'base url' => [['engines' => ['anthropic' => ['base_url' => 'http://api.example.com']]], 'base_url must be an https URL'];
        yield 'base url type' => [['engines' => ['anthropic' => ['base_url' => 1]]], 'base_url must be an https URL'];
        yield 'local base url' => [['engines' => ['openai_compatible' => ['base_url' => 'ftp://models.example.net']]], 'openai_compatible.base_url must be an http(s) URL'];
        yield 'local base url user info' => [['engines' => ['openai_compatible' => ['base_url' => 'https://user:pass@models.example.net/v1']]], 'openai_compatible.base_url must be an http(s) URL'];
        yield 'local base url query' => [['engines' => ['openai_compatible' => ['base_url' => 'https://models.example.net/v1?key=x']]], 'openai_compatible.base_url must be an http(s) URL'];
        yield 'local base url type' => [['engines' => ['openai_compatible' => ['base_url' => 1]]], 'openai_compatible.base_url must be an http(s) URL'];
        yield 'local plain http' => [['engines' => ['openai_compatible' => ['base_url' => 'http://192.168.1.20:8080/v1']]], 'base_url is plain http'];
        yield 'local allow http alone' => [['engines' => ['openai_compatible' => ['allow_http' => true]]], 'allow_http needs allow_private'];
        yield 'local enabled without url' => [['engines' => ['openai_compatible' => ['enabled' => true]]], 'openai_compatible.enabled needs base_url'];
        yield 'local literal key' => [['engines' => ['openai_compatible' => ['api_key' => 'local-test-key']]], 'api_key must be an %env()% placeholder'];
        yield 'local key type' => [['engines' => ['openai_compatible' => ['api_key' => 5]]], 'api_key must be an %env()% placeholder'];
        yield 'local structured output' => [['engines' => ['openai_compatible' => ['structured_output' => 'text']]], 'structured_output'];
        yield 'local pages' => [['engines' => ['openai_compatible' => ['max_pages' => 51]]], 'max_pages'];
        yield 'local response cap' => [['engines' => ['openai_compatible' => ['max_response_bytes' => 1024]]], 'max_response_bytes'];
        yield 'path prefix' => [['ui' => ['path_prefix' => 'relative']], 'path_prefix must be an absolute path'];
        yield 'path prefix slashes' => [['ui' => ['path_prefix' => '/a//b']], 'path_prefix must be an absolute path'];
        yield 'path prefix placeholder' => [['ui' => ['path_prefix' => '/{tenant}/docs']], 'path_prefix must be an absolute path'];
        yield 'path prefix type' => [['ui' => ['path_prefix' => 1]], 'path_prefix must be an absolute path'];
        yield 'api path prefix' => [['api' => ['path_prefix' => 'api']], 'api.path_prefix must be an absolute path'];
        yield 'api path prefix placeholder' => [['api' => ['path_prefix' => '/{tenant}']], 'api.path_prefix must be an absolute path'];
        yield 'api page size' => [['api' => ['per_page' => 201]], 'per_page'];
        yield 'allow all' => [['security' => ['access_checker' => 'allow_all']], 'allow_all needs allow_unauthenticated'];
        yield 'unknown key' => [['unknown' => true], 'Unrecognized option'];
        yield 'lease' => [['routing' => ['processing_lease' => 10]], 'processing_lease'];
        yield 'confidence' => [['routing' => ['accept_confidence' => 1.5]], 'accept_confidence'];
        yield 'runtime source' => [['runtime' => ['max_pages' => ['source' => 'file']]], 'source'];
        yield 'party key secret short' => [['party_keys' => ['enabled' => true, 'secret' => 'short']], 'every party_keys.previous secret must be at least 32 bytes'];
        yield 'party key previous short' => [['party_keys' => ['enabled' => true, 'secret' => str_repeat('k', 32), 'previous' => ['k0' => 'short']]], 'must be at least 32 bytes'];
        yield 'party key id reused' => [['party_keys' => ['enabled' => true, 'secret' => str_repeat('k', 32), 'key_id' => 'k2', 'previous' => ['k2' => str_repeat('p', 32)]]], 'must not reuse the current party_keys.key_id'];
        yield 'party key previous type' => [['party_keys' => ['enabled' => true, 'secret' => str_repeat('k', 32), 'previous' => ['k0' => 5]]], 'must be at least 32 bytes'];
        yield 'csv header' => [['engines' => ['csv' => ['mappings' => ['bank' => ['columns' => []]]]]], 'header'];
    }

    #[Test]
    public function theNorma43AndExportDefaults(): void
    {
        $defaults = self::process([]);
        self::assertSame(['split_accounts' => true, 'max_accounts' => 20], self::at($defaults, 'engines', 'norma43'));
        self::assertFalse(self::at($defaults, 'export', 'include_address'));
        $set = self::process(['engines' => ['norma43' => ['split_accounts' => false, 'max_accounts' => 200]], 'export' => ['include_address' => true]]);
        self::assertSame(['split_accounts' => false, 'max_accounts' => 200], self::at($set, 'engines', 'norma43'));
        self::assertTrue(self::at($set, 'export', 'include_address'));
    }

    #[Test]
    public function theLocalModelEngineDefaultsAndAcceptedForms(): void
    {
        $defaults = self::process([]);
        self::assertSame(['enabled' => false, 'base_url' => null, 'allow_private' => false, 'allow_http' => false, 'api_key' => null, 'model' => null, 'structured_output' => 'json_schema', 'count_in_budget' => true, 'max_pages' => 10, 'max_tokens' => 8000, 'timeout' => 180.0, 'max_response_bytes' => 4194304, 'region' => null, 'retention' => null], self::at($defaults, 'engines', 'openai_compatible'));
        self::assertSame('document_extract.openai_compatible_api_key', self::at($defaults, 'runtime', 'openai_compatible_api_key', 'key'));
        self::assertSame('document_extract.openai_compatible_model', self::at($defaults, 'runtime', 'openai_compatible_model', 'key'));

        $lan = self::process(['engines' => ['openai_compatible' => ['enabled' => true, 'base_url' => 'http://192.168.1.20:8080/v1', 'allow_private' => true, 'allow_http' => true, 'api_key' => '%env(LOCAL_MODEL_KEY)%', 'model' => 'local-vision']]]);
        self::assertSame('http://192.168.1.20:8080/v1', self::at($lan, 'engines', 'openai_compatible', 'base_url'));
        self::assertSame('https://[fd00::20]:8443', self::at(self::process(['engines' => ['openai_compatible' => ['base_url' => 'https://[fd00::20]:8443']]]), 'engines', 'openai_compatible', 'base_url'));
        self::assertSame('%env(LOCAL_MODEL_URL)%', self::at(self::process(['engines' => ['openai_compatible' => ['enabled' => true, 'base_url' => '%env(LOCAL_MODEL_URL)%']]]), 'engines', 'openai_compatible', 'base_url'));
    }

    /**
     * @param array<string, mixed> $config
     */
    #[Test]
    #[DataProvider('invalid')]
    public function invalidValuesFailTheBuild(array $config, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        self::process($config);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private static function process(array $config): array
    {
        $tree = new TreeBuilder('nowo_document_extract_kit');
        ConfigurationTree::define($tree->getRootNode());

        /** @var array<string, mixed> $processed */
        $processed = (new Processor())->process($tree->buildTree(), [$config]);

        return $processed;
    }

    /**
     * A nested value of the processed configuration.
     */
    private static function at(mixed $value, string ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }
}
