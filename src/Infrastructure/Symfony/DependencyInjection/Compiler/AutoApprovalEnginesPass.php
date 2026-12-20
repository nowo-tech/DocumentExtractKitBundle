<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Nowo\DocumentExtractKitBundle\Application\AutoApproval;
use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\CardStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\DeliveryNoteType;
use Nowo\DocumentExtractKitBundle\Domain\Type\InvoiceType;
use Nowo\DocumentExtractKitBundle\Domain\Type\PurchaseOrderType;
use Nowo\DocumentExtractKitBundle\Domain\Type\ReceiptType;
use Nowo\DocumentExtractKitBundle\Domain\Type\TransferReceiptType;
use Nowo\DocumentExtractKitBundle\Domain\Type\UtilityBillType;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function array_diff;
use function array_filter;
use function array_values;
use function implode;
use function is_array;
use function is_string;

/**
 * Logs a container build warning when auto-approval may be on, `auto_approval.engines` lists an engine that is not
 * one of the deterministic bank-file parsers, and `auto_approval.document_types` lists a type that is not built in.
 *
 * Since 0.2.1 the built-in types declare their material fields (owner decision B on the confidence gate): an empty
 * material field counts as 0 in the read confidence, so the 0.2.0 warning for every non-parser engine is no longer
 * needed for them. A host type declares its own fields through `AbstractDocumentType::autoApprovalFields()` (empty by
 * default), which the build cannot see; until it does, its empty fields are left out of the read confidence and a
 * sparse OCR or model reading can pass `min_confidence` more easily. The warning names those types and goes to the
 * container compiler log; nothing is refused.
 */
final class AutoApprovalEnginesPass implements CompilerPassInterface
{
    /** The built-in document types (each declares its material fields). */
    public const BUILT_IN_TYPES = [
        InvoiceType::NAME, ReceiptType::NAME, BankStatementType::NAME, TransferReceiptType::NAME, CardStatementType::NAME,
        UtilityBillType::NAME, PurchaseOrderType::NAME, DeliveryNoteType::NAME,
    ];

    /** Argument index of `$enabled` in the {@see AutoApproval} definition. */
    private const ENABLED = 7;

    /** Argument index of `$documentTypes` in the {@see AutoApproval} definition. */
    private const DOCUMENT_TYPES = 8;

    /** Argument index of `$engines` in the {@see AutoApproval} definition. */
    private const ENGINES = 9;

    /**
     * Logs the warning when an enabled (or env-switched) auto-approval lists a non-parser engine for a host type.
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(AutoApproval::class)) {
            return;
        }
        $arguments = $container->getDefinition(AutoApproval::class)->getArguments();
        $engines   = $arguments[self::ENGINES] ?? [];
        $types     = $arguments[self::DOCUMENT_TYPES] ?? [];
        if (($arguments[self::ENABLED] ?? false) === false || !is_array($engines) || !is_array($types)) {
            return;
        }
        $others = array_values(array_diff(array_filter($engines, is_string(...)), AutoApproval::DEFAULT_ENGINES));
        $hosts  = array_values(array_diff(array_filter($types, is_string(...)), self::BUILT_IN_TYPES));
        if ($others !== [] && $hosts !== []) {
            $container->log($this, '[WARNING] nowo_document_extract_kit.auto_approval.engines lists engines that are not bank-file parsers ('
                . implode(', ', $others) . ') for document types that are not built in (' . implode(', ', $hosts) . '): unless such a type declares its material fields (AbstractDocumentType::autoApprovalFields()), its read confidence counts only the fields that were filled, so a sparse reading can pass min_confidence. Every other gate still applies.');
        }
    }
}
