<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentExtracted;
use Nowo\DocumentExtractKitBundle\Domain\Event\ExtractionUsageRecorded;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionResult;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Port\BudgetRequest;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionBudgetGuardInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionQueueInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\SourceFileStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantPolicyInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Processes one stored document: claims it (a conditional update, so a redelivered message or a second worker does
 * nothing), runs the engine cascade, normalises and validates each candidate, keeps the best one and stores it for
 * review. Parsers run first; a remote engine runs only when the env kill switch, the tenant opt-in, the page limit and
 * the budget guard all allow it; the cascade stops at the first candidate without errors whose confidence reaches
 * `routing.accept_confidence`. With no candidate, a transient failure is retried later, a budget denial defers the
 * document (re-queued by `nowo:document-extract:requeue`), anything else fails it.
 *
 * Document text and model answers are untrusted data: they only fill the schema, are normalised and validated, and
 * never choose what the bundle does next. Logs carry ids, engine names and reason codes, never content.
 */
final readonly class ExtractionPipeline
{
    /**
     * Collaborators.
     */
    public function __construct(
        private ExtractionStoreInterface $store,
        private SourceFileStoreInterface $sources,
        private DocumentTypeRegistry $types,
        private EngineRegistry $engines,
        private Settings $settings,
        private TenantPolicyInterface $tenantPolicy,
        private ExtractionBudgetGuardInterface $budget,
        private PartyMatcher $parties,
        private WriteRunnerInterface $writer,
        private ExtractionQueueInterface $queue,
        private EventDispatcherInterface $events,
        private ClockInterface $clock,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Processes the document when it is waiting (`queued` or `deferred`); otherwise does nothing.
     *
     * @return ExtractionStatus|null the status it ended in, or null when it was not claimable
     */
    public function process(DocumentId $id): ?ExtractionStatus
    {
        $current = $this->store->find($id);
        if ($current === null || !$current->status->isClaimable()) {
            return null;
        }
        $claimed = $this->with($current, ['status' => ExtractionStatus::Processing, 'attempts' => $current->attempts + 1]);
        if (!$this->writer->write(fn (): bool => $this->store->update($claimed, $current->version))) {
            return null;
        }

        $usage   = [];
        $outcome = $this->run($claimed, $usage);
        $next    = $this->with($claimed, $outcome);
        if (!$this->writer->write(fn (): bool => $this->store->update($next, $claimed->version))) {
            // Changed meanwhile (erased, requeued by an operator): its new state wins.
            return null;
        }

        foreach ($usage as $event) {
            $this->events->dispatch($event);
        }
        if ($next->status === ExtractionStatus::Deferred && $next->failure !== 'budget') {
            $this->queue->enqueue($id, $this->settings->retryDelay);
        }
        if ($next->status === ExtractionStatus::PendingReview || $next->status === ExtractionStatus::Failed) {
            $this->events->dispatch(new DocumentExtracted($id, $next->tenant, $next->documentType, $next->status, $next->engine, $next->confidence, $next->errorCount(), $next->subject));
        }
        $this->logger->info('Document extract: processed.', ['document_id' => $id->value, 'status' => $next->status->value, 'engine' => $next->engine, 'reason' => $next->failure]);

        return $next->status;
    }

    /**
     * The changes the run leads to.
     *
     * @param list<ExtractionUsageRecorded> $usage filled with the engine calls made
     *
     * @return array<string, mixed>
     */
    private function run(Extraction $doc, array &$usage): array
    {
        $type = $this->types->get($doc->documentType);
        if ($type === null) {
            return ['status' => ExtractionStatus::Failed, 'failure' => 'document_type'];
        }
        if ($doc->isSourcePurged()) {
            return ['status' => ExtractionStatus::Failed, 'failure' => 'source_purged'];
        }
        try {
            $bytes = $this->sources->read($doc->source->reference);
        } catch (Throwable $e) {
            $this->logger->warning('Document extract: the source file could not be read.', ['document_id' => $doc->id->value, 'exception_class' => $e::class]);

            return $this->retryOrFail($doc, 'source_unreadable');
        }
        $input = new ExtractionInput($doc->id, $doc->tenant, $doc->source->mediaType, $bytes, $doc->source->pages);

        $best        = null;
        $transient   = false;
        $budgetDenied = false;
        foreach ($this->engines->all() as $engine) {
            if (!$engine->isAvailable() || !$engine->supports($input, $type)) {
                continue;
            }
            if ($engine->kind() === EngineKind::Remote) {
                $allowed = $this->remoteAllowed($engine, $input);
                if ($allowed !== true) {
                    $budgetDenied = $budgetDenied || $allowed === 'budget';
                    continue;
                }
            }
            $result = $this->attempt($engine, $input, $type, $doc, $usage, $transient);
            if ($result === null) {
                continue;
            }
            if ($best === null || $this->better($result, $best)) {
                $best = $result;
            }
            if ($result->report->errorCount() === 0 && $result->report->confidence() >= $this->settings->acceptConfidence) {
                break;
            }
        }

        if ($best !== null) {
            return [
                'status'          => ExtractionStatus::PendingReview,
                'engine'          => $best->engine,
                'model'           => $best->model,
                'confidence'      => $best->report->confidence(),
                'payload'         => $best->payload,
                'issues'          => $best->report->issues,
                'fieldConfidence' => $best->report->fieldConfidence,
                'partyMatches'    => $this->parties->match($doc->tenant, $type, $best->payload),
                'failure'         => null,
            ];
        }
        if ($transient) {
            return $this->retryOrFail($doc, 'engine_unavailable');
        }
        if ($budgetDenied) {
            return ['status' => ExtractionStatus::Deferred, 'failure' => 'budget'];
        }

        return ['status' => ExtractionStatus::Failed, 'failure' => 'no_engine'];
    }

    /**
     * True when a remote engine may run for this input, else the reason (`disabled`, `tenant`, `pages`, `budget`).
     */
    private function remoteAllowed(DocumentExtractorInterface $engine, ExtractionInput $input): true|string
    {
        if (!$this->settings->remoteEnabled) {
            return 'disabled';
        }
        if (!$this->tenantPolicy->allowsRemote($input->tenant, $engine->name())) {
            return 'tenant';
        }
        if ($input->pages > $this->settings->remoteMaxPages) {
            return 'pages';
        }
        try {
            $granted = $this->budget->reserve(new BudgetRequest($input->tenant, $input->documentId, $engine->name(), $input->pages));
        } catch (Throwable $e) {
            $this->logger->warning('Document extract: the budget guard failed; the remote engine is skipped.', ['exception_class' => $e::class]);
            $granted = false;
        }

        return $granted ? true : 'budget';
    }

    /**
     * One engine run: null when it declined or failed.
     *
     * @param list<ExtractionUsageRecorded> $usage
     */
    private function attempt(DocumentExtractorInterface $engine, ExtractionInput $input, DocumentTypeInterface $type, Extraction $doc, array &$usage, bool &$transient): ?ExtractionResult
    {
        try {
            $candidate = $engine->extract($input, $type);
        } catch (EngineDeclinedException) {
            return null;
        } catch (EngineFailedException $e) {
            $transient = $transient || $e->transient;
            $usage[]   = $this->usage($engine, $doc, null, new EngineUsage($engine->kind() === EngineKind::Remote ? $input->pages : 0), false);
            $this->logger->warning('Document extract: an engine failed.', ['document_id' => $doc->id->value, 'engine' => $engine->name(), 'reason' => $e->reason, 'transient' => $e->transient]);

            return null;
        } catch (Throwable $e) {
            $usage[] = $this->usage($engine, $doc, null, new EngineUsage(), false);
            $this->logger->error('Document extract: an engine threw an unexpected exception.', ['document_id' => $doc->id->value, 'engine' => $engine->name(), 'exception_class' => $e::class]);

            return null;
        }
        $usage[] = $this->usage($engine, $doc, $candidate->model, $candidate->usage, true);
        $payload = $type->normalise($candidate->fields);
        $report  = $type->validate($payload, $candidate->fieldConfidence, $candidate->defaultConfidence);

        return new ExtractionResult($engine->name(), $candidate->model, $payload, $report);
    }

    /**
     * The usage event of one engine call.
     */
    private function usage(DocumentExtractorInterface $engine, Extraction $doc, ?string $model, EngineUsage $usage, bool $succeeded): ExtractionUsageRecorded
    {
        return new ExtractionUsageRecorded(
            $doc->id,
            $doc->tenant,
            $engine->name(),
            $engine->kind(),
            $model,
            $usage->pages,
            $usage->inputTokens,
            $usage->outputTokens,
            $usage->estimatedCostMicros,
            $usage->costCurrency,
            $succeeded,
            $doc->subject,
        );
    }

    /**
     * Whether `$a` beats `$b`: fewer errors, then higher confidence.
     */
    private function better(ExtractionResult $a, ExtractionResult $b): bool
    {
        return [$a->report->errorCount(), -$a->report->confidence()] < [$b->report->errorCount(), -$b->report->confidence()];
    }

    /**
     * Deferred for a retry, or failed after the last attempt.
     *
     * @return array<string, mixed>
     */
    private function retryOrFail(Extraction $doc, string $reason): array
    {
        return $doc->attempts < $this->settings->maxAttempts
            ? ['status' => ExtractionStatus::Deferred, 'failure' => $reason]
            : ['status' => ExtractionStatus::Failed, 'failure' => $reason];
    }

    /**
     * A copy with changes, the next version and the current time.
     *
     * @param array<string, mixed> $changes
     */
    private function with(Extraction $doc, array $changes): Extraction
    {
        return ExtractionChanges::apply($doc, $changes, $this->clock->now());
    }
}
