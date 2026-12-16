<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Nowo\DocumentExtractKitBundle\Bridge\AuditKit\AuditKitAuditSink;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractAuditSinkInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Switches the audit sink to the audit bundle's action log when `audit.auditkit` is on and its recorder service
 * exists (else the log sink stays).
 */
final class AuditSinkPass implements CompilerPassInterface
{
    /** The audit bundle's recorder service id. */
    private const RECORDER = 'Nowo\\AuditKitBundle\\ActionLog\\ActionLogRecorderInterface';

    /**
     * Applies the switch.
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(AuditKitAuditSink::class)) {
            return;
        }
        if ($container->has(self::RECORDER)) {
            $container->setAlias(DocumentExtractAuditSinkInterface::class, AuditKitAuditSink::class);

            return;
        }
        $container->removeDefinition(AuditKitAuditSink::class);
    }
}
