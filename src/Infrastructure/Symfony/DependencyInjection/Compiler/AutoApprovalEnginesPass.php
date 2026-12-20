<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Nowo\DocumentExtractKitBundle\Application\AutoApproval;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function array_diff;
use function array_filter;
use function array_values;
use function implode;
use function is_array;
use function is_string;

/**
 * Logs a container build warning when `auto_approval.engines` lists an engine that is not one of the deterministic
 * bank-file parsers while auto-approval may be on (provisional, ZNT owner decision on the confidence gate). The read
 * confidence leaves empty fields out, so an OCR or model engine that fills few fields can reach the threshold more
 * easily than its document confidence suggests; a material-field floor is planned for 0.2.1. The warning goes to the
 * container compiler log; nothing is refused.
 */
final class AutoApprovalEnginesPass implements CompilerPassInterface
{
    /** Argument index of `$enabled` in the {@see AutoApproval} definition. */
    private const ENABLED = 7;

    /** Argument index of `$engines` in the {@see AutoApproval} definition. */
    private const ENGINES = 9;

    /**
     * Logs the warning when an enabled (or env-switched) auto-approval lists a non-parser engine.
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(AutoApproval::class)) {
            return;
        }
        $arguments = $container->getDefinition(AutoApproval::class)->getArguments();
        $engines   = $arguments[self::ENGINES] ?? [];
        if (($arguments[self::ENABLED] ?? false) === false || !is_array($engines)) {
            return;
        }
        $others = array_values(array_diff(array_filter($engines, is_string(...)), AutoApproval::DEFAULT_ENGINES));
        if ($others !== []) {
            $container->log($this, '[WARNING] nowo_document_extract_kit.auto_approval.engines lists engines that are not bank-file parsers ('
                . implode(', ', $others) . '): their read confidence counts only the fields they filled, so a sparse reading can pass min_confidence. Every other gate still applies; a material-field floor is planned for 0.2.1.');
        }
    }
}
