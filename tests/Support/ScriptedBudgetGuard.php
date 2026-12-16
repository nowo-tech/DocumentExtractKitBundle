<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Domain\Port\BudgetDecision;
use Nowo\DocumentExtractKitBundle\Domain\Port\BudgetRequest;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionBudgetGuardInterface;
use Throwable;

use function array_shift;
use function count;

/**
 * {@see ExtractionBudgetGuardInterface} answering scripted decisions (default: grant with reservation `res-N`);
 * records reservations, settlements and releases. Each hook makes the matching call throw.
 */
final class ScriptedBudgetGuard implements ExtractionBudgetGuardInterface
{
    /** @var list<BudgetDecision> */
    public array $decisions = [];

    /** @var list<BudgetRequest> */
    public array $requests = [];

    /** @var list<array{string, EngineUsage}> */
    public array $settled = [];

    /** @var list<string> */
    public array $released = [];

    public ?Throwable $reserveFailure = null;

    public ?Throwable $settleFailure = null;

    public ?Throwable $releaseFailure = null;

    public function reserve(BudgetRequest $request): BudgetDecision
    {
        $this->requests[] = $request;
        if ($this->reserveFailure instanceof Throwable) {
            throw $this->reserveFailure;
        }

        return array_shift($this->decisions) ?? BudgetDecision::grant('res-' . count($this->requests));
    }

    public function settle(string $reservationId, EngineUsage $actual): void
    {
        if ($this->settleFailure instanceof Throwable) {
            throw $this->settleFailure;
        }
        $this->settled[] = [$reservationId, $actual];
    }

    public function release(string $reservationId): void
    {
        if ($this->releaseFailure instanceof Throwable) {
            throw $this->releaseFailure;
        }
        $this->released[] = $reservationId;
    }
}
