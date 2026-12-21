<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Symfony\Component\DependencyInjection\EnvVarLoaderInterface;

/**
 * Environment variables of one test kernel, given to its constructor (the process environment stays untouched).
 */
final readonly class TestEnv implements EnvVarLoaderInterface
{
    /**
     * @param array<string, string> $vars
     */
    public function __construct(private array $vars)
    {
    }

    /**
     * @return array<string, string>
     */
    public function loadEnvVars(): array
    {
        return $this->vars;
    }
}
