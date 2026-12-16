<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

/**
 * Consulted before every remote engine call, built-in or host engine. Answering true reserves the call (it counts
 * against the budget even when the call then fails). The default guard enforces the bundle's per-tenant daily cap of
 * calls and pages; a host aliases this port to enforce its own (organisation AI budgets…). A denial never fails the
 * document: the pipeline falls back to the local engine, or defers the document until the next day.
 */
interface ExtractionBudgetGuardInterface
{
    /**
     * Whether the call may go ahead (and reserve it when it may).
     */
    public function reserve(BudgetRequest $request): bool;
}
