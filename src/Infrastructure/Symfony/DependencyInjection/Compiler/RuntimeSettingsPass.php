<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use LogicException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Fails the build when a setting reads the database (`runtime.<setting>.source` db / db_then_env) but the
 * runtime-setting resolver is missing, instead of silently keeping the configured values.
 */
final class RuntimeSettingsPass implements CompilerPassInterface
{
    /** Parameter set by the extension: whether any setting uses a runtime source. */
    public const PARAMETER = 'nowo_document_extract_kit.runtime_settings';

    /** The contract's resolver service id. */
    private const RESOLVER = 'Nowo\\RuntimeSettingContract\\Contract\\RuntimeSettingResolver';

    /**
     * Throws when the resolver is needed and missing.
     *
     * @throws LogicException
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(self::PARAMETER) || $container->getParameter(self::PARAMETER) !== true) {
            return;
        }
        if (!$container->has(self::RESOLVER)) {
            throw new LogicException('nowo_document_extract_kit: a runtime setting reads the database (runtime.*.source) but the runtime-setting resolver is missing. Register Nowo\RuntimeSettingContract\Bridge\Symfony\NowoRuntimeSettingBundle and bind its source, or keep every runtime.*.source at env.');
        }
    }
}
