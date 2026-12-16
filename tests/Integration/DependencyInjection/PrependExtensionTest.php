<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\DependencyInjection;

use Nowo\DocumentExtractKitBundle\NowoDocumentExtractKitBundle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\Filesystem\Filesystem;

use function dirname;
use function is_array;
use function sys_get_temp_dir;

/**
 * The bundle's prepend: Doctrine mapping (XML by default, attributes on request) on the configured or default entity
 * manager, the Twig namespace (host overrides first) and the FormKit profile unless the host declares it.
 */
#[CoversClass(NowoDocumentExtractKitBundle::class)]
final class PrependExtensionTest extends TestCase
{
    #[Test]
    public function theXmlMappingGoesToTheDefaultEntityManager(): void
    {
        $builder = $this->prepend(['doctrine' => []]);

        $mapping = $this->mapping($builder, 'default');
        self::assertSame('xml', $mapping['type']);
        self::assertSame(dirname(__DIR__, 3) . '/src/Resources/config/doctrine', $mapping['dir']);
        self::assertSame('Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity', $mapping['prefix']);
        self::assertFalse($mapping['is_bundle']);
    }

    #[Test]
    public function theAttributeMappingGoesToTheConfiguredEntityManager(): void
    {
        $builder = $this->prepend(['doctrine' => []], [['doctrine' => ['entity_manager' => 'docs', 'mapping' => 'attribute']]]);

        $mapping = $this->mapping($builder, 'docs');
        self::assertSame('attribute', $mapping['type']);
        self::assertSame(dirname(__DIR__, 3) . '/src/Infrastructure/Doctrine/Entity', $mapping['dir']);
    }

    #[Test]
    public function anEmptyEntityManagerNameMeansTheHostDefault(): void
    {
        $builder = $this->prepend(['doctrine' => [['orm' => ['default_entity_manager' => 'main']]]], [['doctrine' => ['entity_manager' => 'docs']], ['doctrine' => ['entity_manager' => '']], ['doctrine' => 'none']]);

        self::assertSame('xml', $this->mapping($builder, 'main')['type']);
    }

    #[Test]
    public function withoutADefaultTheFirstDeclaredEntityManagerIsUsed(): void
    {
        $builder = $this->prepend(['doctrine' => [['dbal' => []], ['orm' => ['entity_managers' => ['primary' => [], 'secondary' => []]]], ['orm' => ['entity_managers' => ['third' => []]]]]]);

        self::assertSame('xml', $this->mapping($builder, 'primary')['type']);
    }

    #[Test]
    public function withoutDoctrineNothingIsPrependedForIt(): void
    {
        $builder = $this->prepend([]);

        self::assertFalse($builder->hasExtension('doctrine'));
        self::assertSame([], $builder->getExtensionConfig('twig'));
    }

    #[Test]
    public function theTwigNamespaceListsHostOverridesFirst(): void
    {
        $project = sys_get_temp_dir() . '/nowo-document-extract-project';
        $files   = new Filesystem();
        $files->remove($project);
        $files->mkdir($project . '/templates/bundles/NowoDocumentExtractKitBundle');

        $builder = $this->prepend(['twig' => []], [], ['kernel.project_dir' => $project]);

        $paths = self::twigPaths($builder);
        self::assertSame([
            $project . '/templates/bundles/NowoDocumentExtractKitBundle' => 'NowoDocumentExtractKitBundle',
            dirname(__DIR__, 3) . '/src/Resources/views'                 => 'NowoDocumentExtractKitBundle',
        ], $paths);
        $files->remove($project);

        $builder = $this->prepend(['twig' => []], [], ['kernel.project_dir' => $project]);
        self::assertSame([dirname(__DIR__, 3) . '/src/Resources/views' => 'NowoDocumentExtractKitBundle'], self::twigPaths($builder));
    }

    /**
     * The `paths` of the first Twig configuration (typed loosely across Symfony versions).
     */
    private static function twigPaths(ContainerBuilder $builder): mixed
    {
        $config = $builder->getExtensionConfig('twig')[0] ?? null;

        return is_array($config) ? ($config['paths'] ?? null) : null;
    }

    #[Test]
    public function theFormKitProfileIsPrependedUnlessTheHostDeclaresIt(): void
    {
        $builder = $this->prepend(['nowo_form_kit' => [['profiles' => ['other' => []]]]]);
        $configs = $builder->getExtensionConfig('nowo_form_kit');
        self::assertCount(2, $configs);
        self::assertSame([
            'alias'              => 'document_extract_kit',
            'translation_domain' => 'NowoDocumentExtractKitBundle',
            'defaults'           => ['attr' => ['class' => 'nowo-ui-input'], 'row_attr' => []],
        ], self::at($configs[0] ?? [], 'profiles', 'document_extract_kit'));

        $builder = $this->prepend(['nowo_form_kit' => [['profiles' => ['document_extract_kit' => ['alias' => 'mine']]]]]);
        self::assertCount(1, $builder->getExtensionConfig('nowo_form_kit'));
    }

    /**
     * Runs the bundle's prepend on a builder with stub extensions and their existing configurations.
     *
     * @param array<string, list<array<string, mixed>>> $extensions alias => configurations already declared by the host
     * @param list<array<string, mixed>> $bundleConfigs `nowo_document_extract_kit` configurations
     * @param array<string, string> $parameters
     */
    private function prepend(array $extensions, array $bundleConfigs = [], array $parameters = []): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.environment', 'test');
        $builder->setParameter('kernel.build_dir', sys_get_temp_dir());
        foreach ($parameters as $name => $value) {
            $builder->setParameter($name, $value);
        }
        foreach ($extensions as $alias => $configs) {
            $builder->registerExtension(self::stub($alias));
            foreach ($configs as $config) {
                $builder->loadFromExtension($alias, $config);
            }
        }
        $bundle    = new NowoDocumentExtractKitBundle();
        $extension = $bundle->getContainerExtension();
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);
        $builder->registerExtension($extension);
        foreach ($bundleConfigs as $config) {
            $builder->loadFromExtension('nowo_document_extract_kit', $config);
        }
        $extension->prepend($builder);

        return $builder;
    }

    /**
     * The bundle's Doctrine mapping prepended for an entity manager.
     *
     * @return array<string, mixed>
     */
    private function mapping(ContainerBuilder $builder, string $manager): array
    {
        /** @var array<string, mixed> $mapping */
        $mapping = self::at($builder->getExtensionConfig('doctrine')[0] ?? [], 'orm', 'entity_managers', $manager, 'mappings', 'NowoDocumentExtractKitBundle');
        self::assertIsArray($mapping);

        return $mapping;
    }

    private static function stub(string $alias): Extension
    {
        return new class($alias) extends Extension {
            public function __construct(private readonly string $alias)
            {
            }

            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getAlias(): string
            {
                return $this->alias;
            }
        };
    }

    /**
     * A nested configuration value.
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
