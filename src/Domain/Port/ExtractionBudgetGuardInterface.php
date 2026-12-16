<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;

/**
 * Consulted before every remote engine call the bundle meters (built-in or host engine; engines metered by the host
 * skip it). A grant reserves; after the call the pipeline settles the reservation with the real usage, or releases
 * it when the provider was not reached (declined, failed before sending). The default guard enforces the bundle's
 * per-tenant daily cap of calls and pages; a host aliases `remote.budget_guard` to its own (organisation AI budgets,
 * per-user caps…). A denial never fails the document: the pipeline falls back to local engines or defers it until
 * `retryAfter`.
 */
interface ExtractionBudgetGuardInterface
{
    /**
     * Whether the call may go ahead (reserving it when it may).
     */
    public function reserve(BudgetRequest $request): BudgetDecision;

    /**
     * Records what a granted call really consumed.
     */
    public function settle(string $reservationId, EngineUsage $actual): void;

    /**
     * Gives back a granted reservation whose call never reached the provider.
     */
    public function release(string $reservationId): void;
}
