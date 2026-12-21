<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Fixtures\App;

use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalWriteRunner;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

use function in_array;
use function str_starts_with;

/**
 * Test overrides applied after every extension: the MockClock as `clock`, a {@see ConflictingWriteRunner} around the
 * bundle's write runner, the synthetic `test.llm_http` as the remote engines' HTTP client (feature `fake_llm`), and every service of the bundle (and a few
 * framework ones the tests read) public, so they survive the removal of unused private services.
 */
final class TestOverridesPass implements CompilerPassInterface
{
    /** Framework services the tests read. */
    private const PUBLIC = ['event_dispatcher', 'security.token_storage', 'security.authorization_checker', 'translator', 'doctrine.dbal.default_connection', 'messenger.transport.async', 'twig', 'router', 'form.factory'];

    public function process(ContainerBuilder $container): void
    {
        $container->setAlias('clock', 'test.mock_clock')->setPublic(true);
        // The bundle's writes go through a runner a test can make give up on a lock conflict.
        $container->register('test.write_runner', ConflictingWriteRunner::class)->setArguments([new Reference(DbalWriteRunner::class)])->setPublic(true);
        $container->setAlias(WriteRunnerInterface::class, 'test.write_runner')->setPublic(true);
        foreach (['openai_compatible', 'anthropic'] as $engine) {
            $id = 'nowo_document_extract_kit.' . $engine . '.http_client';
            if ($container->hasDefinition('test.llm_http') && $container->hasDefinition($id)) {
                $container->setAlias($id, 'test.llm_http');
            }
        }
        foreach ($container->getDefinitions() as $id => $definition) {
            if ($this->exposed($id)) {
                $definition->setPublic(true);
            }
        }
        foreach ($container->getAliases() as $id => $alias) {
            if ($this->exposed($id)) {
                $alias->setPublic(true);
            }
        }
    }

    private function exposed(string $id): bool
    {
        return str_starts_with($id, 'nowo_document_extract_kit.') || str_starts_with($id, 'Nowo\\DocumentExtractKitBundle\\') || in_array($id, self::PUBLIC, true);
    }
}
