<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Fixtures\App;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface;
use Nowo\DocumentExtractKitBundle\Bridge\Messenger\ProcessExtraction;
use Nowo\DocumentExtractKitBundle\NowoDocumentExtractKitBundle;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeImageConverter;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingLogger;
use Nowo\DocumentExtractKitBundle\Tests\Support\TestEnv;
use Nowo\FormKitBundle\NowoFormKitBundle;
use Nowo\RuntimeSettingContract\Bridge\Symfony\NowoRuntimeSettingBundle;
use Nowo\RuntimeSettingContract\InMemory\InMemoryRuntimeSettingStore;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

use function array_replace_recursive;
use function dirname;
use function md5;
use function serialize;
use function sys_get_temp_dir;

/**
 * Kernel of the integration tests: FrameworkBundle, DoctrineBundle and the bundle on the test database; SecurityBundle,
 * Twig, UiKit and FormKit with feature `ui`; Messenger (in-memory `async`), the runtime-setting bundle (in-memory
 * store), an AuditKit recorder (synthetic) on request. The clock is a MockClock (2026-11-24 10:00 UTC), the scanner a
 * {@see CleanScanner}, the audit sink a {@see RecordingAuditSink}, source files under the system temp directory.
 *
 * Hosts: `standard` = default entity manager; `named` = default entity manager `main`; `first` = no default entity
 * manager declared (the first one, `primary`, is used); `second` = the bundle on the entity manager `docs`.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $bundleConfig `nowo_document_extract_kit` configuration (merged over the test defaults)
     * @param array<string, bool> $features ui, api (the API routes; with ui), rate_limit (limiter.document_extract_api: 2 per hour), fake_llm (synthetic test.llm_http as the remote engines' HTTP client), recording_logger, security, no_csrf, messenger, runtime, auditkit, no_doctrine, no_twig, form_kit_profile, quiet, no_debug
     * @param 'first'|'named'|'second'|'standard' $host
     * @param array<string, string> $env environment variables of this kernel
     */
    public function __construct(
        private readonly array $bundleConfig = [],
        private readonly array $features = [],
        private readonly string $host = 'standard',
        private readonly array $env = [],
    ) {
        parent::__construct('test', !($features['no_debug'] ?? false));
    }

    /**
     * The environment variables of this kernel (service `test.env`).
     */
    public function testEnv(): TestEnv
    {
        return new TestEnv($this->env);
    }

    /**
     * The private directory of the stored source files.
     */
    public static function storageDir(): string
    {
        return sys_get_temp_dir() . '/nowo-document-extract-sources';
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        if (!$this->feature('no_doctrine')) {
            yield new DoctrineBundle();
        }
        if ($this->feature('security') || $this->feature('ui')) {
            yield new SecurityBundle();
        }
        if ($this->feature('ui') || $this->feature('twig')) {
            yield new TwigBundle();
            yield new TwigExtraBundle();
        }
        if ($this->feature('ui')) {
            yield new NowoUiKitBundle();
            yield new NowoFormKitBundle();
        }
        if ($this->feature('runtime')) {
            yield new NowoRuntimeSettingBundle();
        }
        yield new NowoDocumentExtractKitBundle();
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 3);
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/nowo-document-extract-kernel/' . $this->id() . '/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir() . '/nowo-document-extract-kernel/' . $this->id() . '/log';
    }

    /**
     * The UI routes (feature `ui`).
     */
    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        if ($this->feature('ui')) {
            $routes->import('.', 'nowo_document_extract_kit');
        }
        if ($this->feature('api')) {
            $routes->import('.', 'nowo_document_extract_kit_api');
        }
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->register('test.mock_clock', MockClock::class)->setArguments(['2026-11-24 10:00:00', 'UTC'])->setPublic(true);
        $container->register('logger', $this->feature('recording_logger') ? RecordingLogger::class : NullLogger::class)->setPublic(true);
        if ($this->feature('fake_llm')) {
            // The remote engines' HTTP client, set by the test (a fake transport, or a real one to a local server).
            $container->register('test.llm_http', HttpClientInterface::class)->setSynthetic(true)->setPublic(true);
        }
        $container->register('test.audit', RecordingAuditSink::class)->setPublic(true);
        $container->register('test.env', TestEnv::class)->setFactory([new Reference('kernel'), 'testEnv'])->addTag('container.env_var_loader');
        $container->register('test.scanner', CleanScanner::class)->setPublic(true);
        $container->register('test.image_converter', FakeImageConverter::class)->setPublic(true);
        $container->register('test.subject_access', HostSubjectAccess::class)->setPublic(true);
        $container->register('test.access_checker', HostAccessChecker::class)->setPublic(true);
        $container->register('test.api_token_handler', TestApiTokenHandler::class);
        $container->register('test.host_settings', HostSettingsProvider::class)->setPublic(true);
        // The local model engine's API key as an env default (test value, never a real secret).
        $container->setParameter('test.local_model_key', 'local-test-key-from-env');
        $container->register('test.cipher', TestPayloadCipher::class)->setPublic(true);
        $container->register('test.tenant_resolver', HeaderTenantResolver::class)->setArguments([new Reference('request_stack')])->setPublic(true);
        if ($this->feature('rate_limit')) {
            // Not reset between the requests of a test (an array cache pool is).
            $container->register('test.limiter_storage', InMemoryStorage::class);
        }
        if ($this->feature('runtime')) {
            $container->register('test.runtime_store', InMemoryRuntimeSettingStore::class)->setPublic(true);
        }
        if ($this->feature('auditkit')) {
            $container->register(ActionLogRecorderInterface::class)->setSynthetic(true)->setPublic(true);
        }
        $container->addCompilerPass(new TestOverridesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -1000);
        $container->addCompilerPass(new CompilerLogPass(), PassConfig::TYPE_BEFORE_REMOVING, -1000);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test'                  => true,
            'secret'                => 'document-extract-test',
            'http_method_override'  => false,
            'handle_all_throwables' => true,
            'php_errors'            => ['log' => true],
            'translator'            => ['fallbacks' => ['en']],
            'cache'                 => ['app' => 'cache.adapter.array'],
            'messenger'             => $this->feature('messenger') ? [
                'transports' => ['async' => 'in-memory://'],
                'routing'    => [ProcessExtraction::class => 'async'],
            ] : false,
        ]);
        if ($this->feature('rate_limit')) {
            $container->extension('framework', ['rate_limiter' => ['document_extract_api' => ['policy' => 'fixed_window', 'limit' => 2, 'interval' => '1 hour', 'lock_factory' => null, 'storage_service' => 'test.limiter_storage']]]);
        }
        if (!$this->feature('no_doctrine')) {
            $url = TestDatabase::url();
            $container->extension('doctrine', match ($this->host) {
                'named'  => ['dbal' => ['url' => $url], 'orm' => ['default_entity_manager' => 'main', 'entity_managers' => ['main' => ['connection' => 'default']]]],
                'first'  => ['dbal' => ['url' => $url], 'orm' => ['entity_managers' => ['primary' => ['connection' => 'default'], 'secondary' => ['connection' => 'default']]]],
                'second' => ['dbal' => ['url' => $url], 'orm' => ['default_entity_manager' => 'default', 'entity_managers' => ['default' => ['connection' => 'default'], 'docs' => ['connection' => 'default']]]],
                default  => ['dbal' => ['url' => $url], 'orm' => ['entity_managers' => ['default' => ['connection' => 'default']]]],
            });
        }
        if ($this->feature('runtime')) {
            $container->extension('nowo_runtime_setting', ['source' => 'test.runtime_store', 'writer' => 'test.runtime_store']);
        }
        if ($this->feature('form_kit_profile')) {
            $container->extension('nowo_form_kit', ['profiles' => ['document_extract_kit' => ['alias' => 'document_extract_kit']]]);
        }
        if ($this->feature('ui')) {
            $container->extension('framework', [
                'router'          => ['utf8' => true],
                'session'         => ['storage_factory_id' => 'session.storage.factory.mock_file'],
                'csrf_protection' => true,
                'form'            => $this->feature('no_csrf') ? ['csrf_protection' => false] : true,
                'validation'      => true,
                'property_access' => true,
            ]);
            $container->extension('twig', ['strict_variables' => true]);
            // symfony/twig-bundle is a runtime dependency (through twig/extra-bundle) while symfony/form is dev-only
            // here, so TwigBundle skips its form services; a host requiring symfony/form gets them.
            $container->import(dirname(__DIR__, 3) . '/vendor/symfony/twig-bundle/Resources/config/form.php');
            $container->extension('security', [
                'password_hashers' => [InMemoryUser::class => 'plaintext'],
                'providers'        => ['memory' => ['memory' => ['users' => [
                    'admin'     => ['password' => 'x', 'roles' => ['ROLE_ADMIN']],
                    'alice'     => ['password' => 'x', 'roles' => ['ROLE_ADMIN']],
                    'bob'       => ['password' => 'x', 'roles' => ['ROLE_ADMIN']],
                    'private'   => ['password' => 'x', 'roles' => ['ROLE_ADMIN']],
                    'reader'    => ['password' => 'x', 'roles' => ['ROLE_ADMIN']],
                    'noapprove' => ['password' => 'x', 'roles' => ['ROLE_ADMIN']],
                    'system'    => ['password' => 'x', 'roles' => ['ROLE_ADMIN']],
                    'viewer'    => ['password' => 'x', 'roles' => ['ROLE_VIEWER']],
                    'nobody'    => ['password' => 'x', 'roles' => ['ROLE_USER']],
                ]]]],
                // The API firewall is stateless with a Bearer token per request, as a host should declare it (ZNT-L3).
                'firewalls' => ($this->feature('api') ? ['api' => ['pattern' => '^/api/', 'stateless' => true, 'provider' => 'memory'] + ($this->feature('api_basic') ? ['http_basic' => true] : ['access_token' => ['token_handler' => 'test.api_token_handler']])] : [])
                    + ['main' => ['lazy' => true, 'provider' => 'memory', 'http_basic' => true]],
            ]);
        } elseif ($this->feature('security')) {
            $container->extension('security', [
                'providers' => ['memory' => ['memory' => ['users' => ['admin' => ['password' => 'x', 'roles' => ['ROLE_ADMIN']]]]]],
                'firewalls' => ['main' => ['lazy' => true, 'provider' => 'memory']],
            ]);
        }
        $defaults = [
            'storage' => ['directory' => self::storageDir()],
            'scanner' => ['service' => 'test.scanner'],
            'audit'   => ['sink' => 'test.audit'],
            // A test-only key, built at runtime (never a real secret).
            'party_keys' => ['enabled' => true, 'secret' => str_repeat('test-party-key-', 3)],
            'engines'    => ['work_dir' => sys_get_temp_dir() . '/nowo-document-extract-work'],
        ];
        $container->extension('nowo_document_extract_kit', array_replace_recursive($defaults, $this->bundleConfig));
    }

    private function feature(string $name): bool
    {
        return $this->features[$name] ?? false;
    }

    private function id(): string
    {
        return md5(serialize([$this->bundleConfig, $this->features, $this->host, TestDatabase::url()]));
    }
}
