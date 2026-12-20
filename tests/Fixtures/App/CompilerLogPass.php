<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Fixtures\App;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function implode;

/**
 * Keeps the container compiler log as the parameter `test.compiler_log` (the kernel writes no log file under PHPUnit),
 * so a test can read the build warnings of the bundle.
 */
final class CompilerLogPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        /** @var list<string> $log */
        $log = $container->getCompiler()->getLog();
        $container->setParameter('test.compiler_log', implode("\n", $log));
    }
}
