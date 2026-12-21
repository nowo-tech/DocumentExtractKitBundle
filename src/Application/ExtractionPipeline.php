<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentApproved;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentExtracted;
use Nowo\DocumentExtractKitBundle\Domain\Event\ExtractionUsageRecorded;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineBudgetExceededException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionResult;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Port\BudgetDecision;
use Nowo\DocumentExtractKitBundle\Domain\Port\BudgetRequest;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionBudgetGuardInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionQueueInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\IdGeneratorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ImageConverterInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfCopyFailure;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfPageCopierInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ScratchFilesInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\SourceFileStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantPolicyInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Support\PanMasker;
use Nowo\DocumentExtractKitBundle\Domain\Support\PngImage;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Domain\Validation\ValidationReport;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function count;
use function fclose;
use function fopen;
use function fwrite;
use function hrtime;
use function in_array;
use function intdiv;
use function is_array;
use function is_resource;
use function is_string;
use function preg_match;
use function rewind;

/**
 * Runs the engine cascade on one waiting document:
 *
 * 1. claim it (conditional update to `processing`, stamped with `claimedAt`: the processing lease starts);
 * 2. copy the source to a private temporary file and try the engines in routing order — parsers first, then local
 *    OCR and remote engines in the configured preference. The text an engine read is handed to the engines after it
 *    (a text-only engine runs on the OCR output). Remote engines run only when the env kill switch is on, the tenant
 *    opted in, the document is short enough and — unless the host meters the engine itself — the budget guard
 *    grants a reservation, settled with the real usage after the call (released when the provider was not reached);
 * 3. stop at the first candidate with no validation error and a confidence at or above the tenant's accept
 *    threshold, else keep the best (fewest errors, then highest confidence);
 * 4. write the outcome conditionally on the claimed version, then dispatch {@see DocumentExtracted}.
 *
 * A file that holds several documents (a Norma 43 file with several accounts, Q-DX2-6) keeps the first on the
 * uploaded extraction and gets one sibling extraction per further document, `pending_review`, with the same source,
 * subjects and uploader, inserted in the same write unit as the outcome and only when that conditional write wins: a
 * lost or replayed run never leaves siblings behind, and a run can never add them twice. Siblings of a re-uploaded file
 * point at the matching sibling of the earlier upload (`duplicateOf`). With `engines.norma43.split_accounts` off the
 * further documents are dropped with the warning `ACCOUNTS_IGNORED`; more than `engines.norma43.max_accounts` fail
 * the file (`too_many_accounts`).
 *
 * Card numbers are masked ({@see PanMasker}) in every payload and in the text handed to the next engines, before
 * anything is stored; a payload that had one masked gets the warning `CARD_NUMBER_MASKED` (so it is never approved
 * automatically).
 *
 * A HEIC / HEIF source (`engines.heic.enabled`, Q-DX2-10) is converted to PNG by {@see ImageConverterInterface} before
 * the first engine; every engine reads the PNG, the source stays as uploaded. Without a usable converter the document
 * fails with `converter` (never decoded in-process); a refused or failed conversion fails it with `image_too_large`,
 * `image_unreadable` or `converter_failed`, a timeout is retried.
 *
 * With {@see ThreeWayMatcher} on, an invoice, purchase order or delivery note that reaches `pending_review` gets its
 * three-way match proposals in the same write unit (proposals only, never a decision).
 *
 * With {@see AutoApproval} on, a document that reaches `pending_review` (and each part of a split file) may be approved
 * automatically in the same write unit, as a separate conditional status change; {@see DocumentExtracted} then
 * {@see DocumentApproved} (`automatic: true`) follow the commit.
 *
 * Each engine call is reported by {@see ExtractionUsageRecorded} right after it returns (before the outcome is
 * written), so a paid call is reported even when the run is then lost. A transient failure defers the document for a
 * retry (failed after the last attempt); a budget denial defers it until `retryAfter` without spending an attempt.
 * Never logs content. Stateless.
 *
 * @phpstan-type Outcome array{status: ExtractionStatus, failure?: string|null, retryAfter?: DateTimeImmutable|null, attempts?: int, claimedAt?: null, sourcePurgeAfter?: DateTimeImmutable, dataPurgeAfter?: DateTimeImmutable|null, engine?: string, model?: string|null, confidence?: float, payload?: array<string, mixed>, issues?: list<Issue>, fieldConfidence?: array<string, float>, partyMatches?: array<string, list<PartyMatch>>, region?: string|null, retention?: string|null, remoteSkipped?: string|null, remoteRetryAfter?: DateTimeImmutable|null, splitGroup?: DocumentId|null, splitPart?: int|null}
 * @phpstan-type Sibling array{payload: array<string, mixed>, report: ValidationReport, partyMatches: array<string, list<PartyMatch>>}
 */
final readonly class ExtractionPipeline
{
    /** The failure code of each final conversion refusal (anything else: `converter_failed`). */
    private const CONVERSION_FAILURES = ['unavailable' => 'converter', 'too_large' => 'image_too_large', 'unreadable' => 'image_unreadable'];

    /**
     * Collaborators.
     */
    public function __construct(
        private ExtractionStoreInterface $store,
        private SourceFileStoreInterface $sources,
        private ScratchFilesInterface $scratch,
        private DocumentTypeRegistry $types,
        private EngineRegistry $engines,
        private Settings $settings,
        private TenantPolicyInterface $tenantPolicy,
        private ExtractionBudgetGuardInterface $budget,
        private PartyMatcher $parties,
        private IdGeneratorInterface $ids,
        private WriteRunnerInterface $writer,
        private ExtractionQueueInterface $queue,
        private EventDispatcherInterface $events,
        private Auditor $audit,
        private ClockInterface $clock,
        private LoggerInterface $logger = new NullLogger(),
        private ?PdfPageCopierInterface $pdfPages = null,
        private ?AutoApproval $autoApproval = null,
        private ?ImageConverterInterface $images = null,
        private int $maxMegapixels = 40,
        private ?ThreeWayMatcher $matcher = null,
    ) {
    }

    /**
     * Processes the document when it is waiting (`queued`, or `deferred` and due); otherwise does nothing.
     *
     * @return ExtractionStatus|null the status it ended in, or null when it was not claimable
     */
    public function process(DocumentId $id): ?ExtractionStatus
    {
        $current = $this->store->find($id);
        $now     = $this->clock->now();
        if (!$current instanceof Extraction || !$current->status->isClaimable() || ($current->retryAfter instanceof DateTimeImmutable && $current->retryAfter > $now)) {
            return null;
        }
        if ($current->attempts >= $this->settings->maxAttempts) {
            // Every attempt was used (a run that never finished, re-queued after its lease): never run it again.
            $next = ExtractionChanges::apply($current, $this->finish($current, ['status' => ExtractionStatus::Failed, 'failure' => 'attempts']), $now);
            if (!$this->writer->write(fn (): bool => $this->store->update($next, $current->version))) {
                return null;
            }

            return $this->extracted($id, $next);
        }
        $claimed = ExtractionChanges::apply($current, ['status' => ExtractionStatus::Processing, 'attempts' => $current->attempts + 1, 'claimedAt' => $now, 'retryAfter' => null], $now);
        if (!$this->writer->write(fn (): bool => $this->store->update($claimed, $current->version))) {
            return null;
        }

        $claim = new Claim($claimed);
        $found = [];
        try {
            $outcome = $this->finish($claimed, $this->run($claim, $found));
        } catch (ClaimLostException) {
            $this->logger->notice('Document extract: the claim was lost during the run; it stopped before the next paid call.', ['document_id' => $id->value]);

            return null;
        }
        $siblings = [];
        if ($outcome['status'] === ExtractionStatus::PendingReview && $found !== []) {
            $outcome  = [...$outcome, 'splitGroup' => $id, 'splitPart' => 1];
            $siblings = $this->siblings($claimed, $outcome, $found);
        }
        $approved = [];
        $next     = $this->rewrite($claim, $outcome, $siblings, $approved);
        if (!$next instanceof Extraction) {
            // Erased, decided or re-queued after the lease meanwhile: its new state wins.
            return null;
        }

        if ($next->status === ExtractionStatus::Deferred && $next->failure !== 'budget') {
            $this->queue->enqueue($id, $this->settings->retryDelay);
        }
        $status = $this->extracted($id, $next);
        foreach ($siblings as $sibling) {
            $this->extracted($sibling->id, $sibling);
        }
        $this->autoApproval?->announce($approved);
        foreach ($approved as $doc) {
            if ($doc->id->value === $id->value) {
                $status = $doc->status;
            }
        }

        return $status;
    }

    /**
     * The sibling extractions of a split file: one per further document, `pending_review`, sharing the source, the
     * uploader, the subjects, the engine and the retention dates of the first; part 2..n of the group named after the
     * first. A re-uploaded file's siblings point at the same part of the earlier upload.
     *
     * @param Outcome $outcome
     * @param list<Sibling> $found
     *
     * @return list<Extraction>
     */
    private function siblings(Extraction $first, array $outcome, array $found): array
    {
        $earlier = [];
        if ($first->duplicateOf instanceof DocumentId) {
            foreach ($this->store->splitGroup($first->tenant, $first->duplicateOf) as $part) {
                if ($part->splitPart !== null) {
                    $earlier[$part->splitPart] = $part->id;
                }
            }
        }
        $now      = $this->clock->now();
        $siblings = [];
        foreach ($found as $i => $sibling) {
            $part       = $i + 2;
            $siblings[] = new Extraction(
                $this->ids->next(),
                $first->tenant,
                $first->documentType,
                ExtractionStatus::PendingReview,
                $first->source,
                $first->uploadedBy,
                $first->createdAt,
                $now,
                subjects: $first->subjects,
                engine: $outcome['engine'] ?? null,
                model: $outcome['model'] ?? null,
                confidence: $sibling['report']->confidence(),
                payload: $sibling['payload'],
                issues: $sibling['report']->issues,
                fieldConfidence: $sibling['report']->fieldConfidence,
                partyMatches: $sibling['partyMatches'],
                attempts: $first->attempts,
                duplicateOf: $earlier[$part] ?? null,
                sourcePurgeAfter: $outcome['sourcePurgeAfter'] ?? null,
                dataPurgeAfter: $outcome['dataPurgeAfter'] ?? null,
                region: $outcome['region'] ?? null,
                retention: $outcome['retention'] ?? null,
                splitGroup: $first->id,
                splitPart: $part,
            );
        }

        return $siblings;
    }

    /**
     * Writes changes to the claimed row. A version bump that kept the claim (a host record linked or unlinked during
     * the run) does not lose the work: the changes are applied to the newer version. Anything else (erased, decided,
     * re-queued after the lease and claimed again) wins, and null is returned.
     *
     * The siblings of a split file are inserted in the same write unit, only when the conditional write wins; so are
     * the automatic approvals of a `pending_review` outcome (`$approved` receives them).
     *
     * @param array{claimedAt: DateTimeImmutable}|Outcome $changes
     * @param list<Extraction> $siblings
     * @param list<Extraction>|null $approved
     *
     * @param-out list<Extraction> $approved
     */
    private function rewrite(Claim $claim, array $changes, array $siblings = [], ?array &$approved = null): ?Extraction
    {
        $approved = [];
        $held     = $claim->doc->claimedAt?->format('Y-m-d H:i:s.u');
        for ($try = 0; $try < 3; ++$try) {
            $base = $claim->doc;
            $next = ExtractionChanges::apply($base, $changes, $this->clock->now());
            // @igor-ignore - WriteRunnerInterface::write() runs the closure (replayed on a deadlock) inside one transaction and never keeps it; $approved is this call's local.
            if ($this->writer->write(function () use ($next, $base, $siblings, &$approved): bool {
                // A replayed unit starts over: nothing it approved before the rollback counts.
                $approved = [];
                if (!$this->store->update($next, $base->version) || !$this->insertAll($siblings)) {
                    return false;
                }
                if ($next->status === ExtractionStatus::PendingReview && $this->autoApproval instanceof AutoApproval) {
                    $approved = $this->autoApproval->approve([$next, ...$siblings]);
                }
                if ($next->status === ExtractionStatus::PendingReview) {
                    // Three-way match proposals (0.2.1) follow the outcome in the same write unit.
                    $this->matcher?->refresh($next);
                }

                return true;
            })) {
                $claim->doc = $next;

                return $next;
            }
            $fresh = $this->store->find($base->id);
            if (!$fresh instanceof Extraction || $fresh->status !== ExtractionStatus::Processing || $fresh->claimedAt?->format('Y-m-d H:i:s.u') !== $held) {
                return null;
            }
            $claim->doc = $fresh;
        }

        return null;
    }

    /**
     * Inserts the siblings of a split file (inside the caller's write unit).
     *
     * @param list<Extraction> $siblings
     */
    private function insertAll(array $siblings): bool
    {
        foreach ($siblings as $sibling) {
            $this->store->insert($sibling);
        }

        return true;
    }

    /**
     * Renews the claim right before a paid (remote) call, atomically on the row version: a run whose lease expired
     * and whose document was claimed again stops here instead of paying for the call a second time.
     *
     * @throws ClaimLostException
     */
    private function renew(Claim $claim): void
    {
        if (!$this->rewrite($claim, ['claimedAt' => $this->clock->now()]) instanceof Extraction) {
            throw new ClaimLostException();
        }
    }

    /**
     * Announces the outcome.
     */
    private function extracted(DocumentId $id, Extraction $next): ExtractionStatus
    {
        $this->events->dispatch(new DocumentExtracted(
            $this->ids->uuid(),
            $this->clock->now(),
            $id,
            $next->tenant,
            $next->version,
            $next->documentType,
            $next->status,
            $next->engine,
            $next->confidence,
            $next->errorCount(),
            $next->subjects,
            $next->failure,
            $next->retryAfter,
            $next->splitGroup,
        ));
        $this->logger->info('Document extract: processed.', ['document_id' => $id->value, 'status' => $next->status->value, 'engine' => $next->engine, 'reason' => $next->failure]);

        return $next->status;
    }

    /**
     * Adds the retention dates of a final outcome and releases the lease.
     *
     * @param Outcome $outcome
     *
     * @return Outcome
     */
    private function finish(Extraction $doc, array $outcome): array
    {
        $outcome['claimedAt'] = null;
        if ($outcome['status'] === ExtractionStatus::Failed) {
            $now                         = $this->clock->now();
            $outcome['sourcePurgeAfter'] = $this->settings->sourcePurgeAfter($doc->tenant, $now);
            $outcome['dataPurgeAfter']   = $this->settings->dataPurgeAfter($doc->tenant, $doc->documentType, ExtractionStatus::Failed, $now);
        } elseif ($outcome['status'] === ExtractionStatus::PendingReview) {
            // An extraction nobody reviews does not stay forever: the decision replaces these dates.
            $expires                     = $this->settings->reviewExpiresAfter($doc->tenant, $this->clock->now());
            $outcome['sourcePurgeAfter'] = $expires;
            $outcome['dataPurgeAfter']   = $expires;
        }

        return $outcome;
    }

    /**
     * The outcome of the run; `$found` receives the further documents of a split file.
     *
     * @param list<Sibling>|null $found
     *
     * @param-out list<Sibling> $found
     *
     * @return Outcome
     */
    private function run(Claim $claim, ?array &$found = null): array
    {
        $found = [];
        $doc   = $claim->doc;
        $type  = $this->types->get($doc->documentType);
        if (!$type instanceof DocumentTypeInterface) {
            return ['status' => ExtractionStatus::Failed, 'failure' => 'document_type'];
        }
        if ($doc->isSourcePurged()) {
            return ['status' => ExtractionStatus::Failed, 'failure' => 'source_purged'];
        }
        // Files a run that died (a fatal error) left behind go first.
        // @igor-ignore - ScratchFilesInterface::sweep() deletes stale temporary files on disk; the service holds no per-request state.
        $this->scratch->sweep();
        $stream = null;
        $path   = null;
        try {
            $stream = $this->sources->read($doc->tenant, $doc->source->reference);
            $path   = $this->scratch->fromStream($stream);
        } catch (Throwable $e) {
            $this->logger->warning('Document extract: the source file could not be read.', ['document_id' => $doc->id->value, 'exception_class' => $e::class]);

            return $this->retryOrFail($doc, 'source_unreadable');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        $png = null;
        try {
            $mediaType = $doc->source->mediaType;
            $read      = $path;
            if (MediaTypes::needsConversion($mediaType)) {
                $png = $this->converted($doc, $path);
                if (is_array($png)) {
                    return $png;
                }
                [$mediaType, $read] = ['image/png', $png];
            }

            return $this->cascade($claim, $type, new ExtractionInput($doc->id, $doc->tenant, $doc->uploadedBy, $mediaType, $read, $doc->source->pages, $doc->subjects), $found);
        } finally {
            // @igor-ignore - ScratchFilesInterface::remove() deletes a temporary file on disk; the service holds no per-request state.
            $this->scratch->remove($path);
            if (is_string($png)) {
                // @igor-ignore - ScratchFilesInterface::remove() deletes a temporary file on disk; the service holds no per-request state.
                $this->scratch->remove($png);
            }
        }
    }

    /**
     * The HEIC / HEIF source converted to a private PNG copy, or the outcome when it cannot be (no in-process
     * fallback: without a usable converter the document fails).
     *
     * @return Outcome|string
     */
    private function converted(Extraction $doc, string $path): array|string
    {
        if (!$this->images instanceof ImageConverterInterface || !$this->images->available()) {
            $this->logger->warning('Document extract: no image converter can read this HEIC / HEIF file.', ['document_id' => $doc->id->value]);

            return ['status' => ExtractionStatus::Failed, 'failure' => 'converter'];
        }
        try {
            $bytes = $this->images->toPng($path);
        } catch (EngineFailedException $e) {
            $this->logger->warning('Document extract: the image conversion failed.', ['document_id' => $doc->id->value, 'reason' => $e->reason, 'transient' => $e->transient]);

            return $e->transient ? $this->retryOrFail($doc, $e->reason === 'work_dir' ? 'work_dir' : 'timeout') : ['status' => ExtractionStatus::Failed, 'failure' => self::CONVERSION_FAILURES[$e->reason] ?? 'converter_failed'];
        }
        // ZNT-I3: a host converter is not trusted either; its output is checked as a PNG within the same caps.
        $refusal = PngImage::refusal($bytes, $this->maxMegapixels);
        if ($refusal !== null) {
            $this->logger->warning('Document extract: the converted image is not an acceptable PNG.', ['document_id' => $doc->id->value, 'reason' => $refusal]);

            return ['status' => ExtractionStatus::Failed, 'failure' => self::CONVERSION_FAILURES[$refusal]];
        }
        $stream = fopen('php://temp', 'w+');
        try {
            if ($stream !== false) {
                fwrite($stream, $bytes);
                rewind($stream);

                return $this->scratch->fromStream($stream);
            }
        } catch (Throwable $e) {
            $this->logger->warning('Document extract: the converted image could not be written.', ['document_id' => $doc->id->value, 'exception_class' => $e::class]);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $this->retryOrFail($doc, 'work_dir');
    }

    /**
     * Tries the engines in order; removes the PDF copy cut for remote engines afterwards.
     *
     * @param list<Sibling>|null $found
     *
     * @param-out list<Sibling> $found
     *
     * @return Outcome
     */
    private function cascade(Claim $claim, DocumentTypeInterface $type, ExtractionInput $input, ?array &$found): array
    {
        $found = [];
        $copy  = null;
        try {
            return $this->tryEngines($claim, $type, $input, $copy, $found);
        } finally {
            if (is_string($copy)) {
                // @igor-ignore - ScratchFilesInterface::remove() deletes a temporary file on disk; the service holds no per-request state.
                $this->scratch->remove($copy);
            }
        }
    }

    /**
     * The PDF cut to its counted pages for a remote engine: made once per run (`$copy`: null not tried yet, else the
     * scratch path or why there is none); {@see PdfCopyFailure::Broken} when no page copier is configured.
     *
     * @param-out PdfCopyFailure|string $copy
     */
    private function remoteCopy(ExtractionInput $input, string|PdfCopyFailure|null &$copy): string|PdfCopyFailure
    {
        if ($copy === null) {
            $copy = $this->pdfPages?->firstPages($input->path, $input->pages, $this->settings->maxBytes($input->tenant)) ?? PdfCopyFailure::Broken;
            if ($copy instanceof PdfCopyFailure) {
                $this->logger->warning('Document extract: the PDF could not be cut to its counted pages; remote engines are skipped.', ['document_id' => $input->documentId->value, 'reason' => $copy->value, 'transient' => $copy->isTransient()]);
            }
        }

        return $copy;
    }

    /**
     * The engine loop of {@see self::cascade()}.
     *
     * @param list<Sibling>|null $found
     *
     * @param-out PdfCopyFailure|string|null $copy
     * @param-out list<Sibling> $found
     *
     * @return Outcome
     */
    private function tryEngines(Claim $claim, DocumentTypeInterface $type, ExtractionInput $input, string|PdfCopyFailure|null &$copy, ?array &$found): array
    {
        $found     = [];
        $doc       = $claim->doc;
        $accept    = $this->settings->acceptConfidence($doc->tenant);
        $best      = null;
        $transient = false;
        $denial    = null;
        $skipped   = null;
        foreach ($this->engines->all() as $engine) {
            if (!$engine->isAvailable($doc->tenant) || !$engine->supports($input, $type)) {
                continue;
            }
            $decision = BudgetDecision::grant();
            if ($engine->kind() === EngineKind::Remote) {
                $decision = $this->remoteDecision($engine, $type, $input);
                if (!$decision->granted) {
                    if ($decision->reason !== null && !in_array($decision->reason, ['disabled', 'tenant', 'pages'], true)) {
                        $denial ??= $decision;
                    }
                    continue;
                }
                // A remote engine gets the PDF rebuilt from the pages that were counted (and capped, and paid for),
                // never the original: a page tree claiming fewer pages than it holds cannot smuggle the rest out.
                // A copy that timed out or could not be written is retried like an unavailable engine; a refused one
                // (too large, hidden pages, broken) is final. Either way the reviewer sees why no remote engine ran.
                if ($input->isPdf() && ($failure = $this->remoteCopy($input, $copy)) instanceof PdfCopyFailure) {
                    $this->release($decision);
                    $this->audit->record(AuditEntry::REMOTE_CALL, AuditEntry::OUTCOME_DENIED, $input->tenant, $input->actor, $input->documentId, 'pdf_copy', ['engine' => $engine->name(), 'copy' => $failure->value]);
                    $skipped   = 'pdf_copy';
                    $transient = $transient || $failure->isTransient();
                    continue;
                }
                try {
                    $this->renew($claim);
                } catch (Throwable $e) {
                    // Lost claim, database or lock failure: the paid call never starts, so its reservation goes back.
                    $this->release($decision);

                    throw $e;
                }
            }
            try {
                $candidate = $this->call($engine, $type, $engine->kind() === EngineKind::Remote && is_string($copy) ? $input->withPath($copy) : $input, $doc, $decision);
            } catch (EngineBudgetExceededException $e) {
                // The engine's own cap (a host-metered engine): audited like a gate denial, kept for the review.
                $denial ??= BudgetDecision::deny(self::budgetCode($e->reason), $e->retryAfter);
                $this->audit->record(AuditEntry::REMOTE_CALL, AuditEntry::OUTCOME_DENIED, $input->tenant, $input->actor, $input->documentId, self::budgetCode($e->reason), ['engine' => $engine->name()]);
                continue;
            } catch (EngineFailedException $e) {
                $transient = $transient || $e->transient;
                continue;
            }
            if (!$candidate instanceof EngineCandidate) {
                continue;
            }
            if ($candidate->text !== null && $candidate->text !== '' && (!$input->hasText() || ($candidate->textConfidence ?? 0.0) > ($input->textConfidence ?? 0.0))) {
                $input = $input->withText(PanMasker::text($candidate->text), $candidate->textConfidence);
            }
            if ($candidate->siblings !== [] && $this->settings->splitAccounts && count($candidate->siblings) + 1 > $this->settings->maxAccounts) {
                $this->logger->warning('Document extract: the file holds more accounts than allowed.', ['document_id' => $doc->id->value, 'engine' => $engine->name(), 'accounts' => count($candidate->siblings) + 1]);

                return ['status' => ExtractionStatus::Failed, 'failure' => 'too_many_accounts'];
            }
            $result = $this->result($engine, $type, $candidate, $doc);
            if (!$best instanceof ExtractionResult || $this->better($result, $best)) {
                $best = $result;
            }
            if ($result->report->errorCount() === 0 && $result->report->confidence() >= $accept) {
                break;
            }
        }

        if ($best instanceof ExtractionResult) {
            foreach ($best->siblings as $sibling) {
                $found[] = [...$sibling, 'partyMatches' => $this->parties->match($doc->tenant, $doc->uploadedBy, $type, $sibling['payload'])];
            }

            return [
                'status'           => ExtractionStatus::PendingReview,
                'engine'           => $best->engine,
                'model'            => $best->model,
                'confidence'       => $best->report->confidence(),
                'payload'          => $best->payload,
                'issues'           => $best->report->issues,
                'fieldConfidence'  => $best->report->fieldConfidence,
                'partyMatches'     => $this->parties->match($doc->tenant, $doc->uploadedBy, $type, $best->payload),
                'region'           => $best->region,
                'retention'        => $best->retention,
                'failure'          => null,
                'remoteSkipped'    => $denial instanceof BudgetDecision ? $denial->reason : $skipped,
                'remoteRetryAfter' => $denial?->retryAfter,
            ];
        }
        if ($transient) {
            return [...$this->retryOrFail($doc, 'engine_unavailable'), 'remoteSkipped' => $skipped];
        }
        if ($denial instanceof BudgetDecision) {
            return ['status' => ExtractionStatus::Deferred, 'failure' => 'budget', 'retryAfter' => $denial->retryAfter, 'attempts' => $doc->attempts - 1];
        }

        return ['status' => ExtractionStatus::Failed, 'failure' => 'no_engine', 'remoteSkipped' => $skipped];
    }

    /**
     * The normalised, masked and validated candidate of one engine, with the further documents of the same file.
     * When siblings are off (`engines.norma43.split_accounts: false`) they are dropped and the first document is
     * flagged with the warning `ACCOUNTS_IGNORED`, so it is never silent.
     */
    private function result(DocumentExtractorInterface $engine, DocumentTypeInterface $type, EngineCandidate $candidate, Extraction $doc): ExtractionResult
    {
        [$payload, $report] = $this->masked($type, $candidate, $candidate->fields);
        $siblings           = [];
        if ($candidate->siblings !== [] && !$this->settings->splitAccounts) {
            $report = new ValidationReport([...$report->issues, Issue::warning('ACCOUNTS_IGNORED', 'account')], $report->fieldConfidence);
        } else {
            foreach ($candidate->siblings as $fields) {
                [$sibling, $siblingReport] = $this->masked($type, $candidate, $fields);
                $siblings[]                = ['payload' => $sibling, 'report' => $siblingReport];
            }
        }

        return new ExtractionResult($engine->name(), $candidate->model, $payload, $report, $engine->region($doc->tenant), $engine->retention($doc->tenant), $siblings);
    }

    /**
     * One document of a candidate normalised, masked and validated; when a card number was masked the report carries
     * the warning `CARD_NUMBER_MASKED` on the first masked field.
     *
     * @param array<array-key, mixed> $fields
     *
     * @return array{array<string, mixed>, ValidationReport}
     */
    private function masked(DocumentTypeInterface $type, EngineCandidate $candidate, array $fields): array
    {
        $normalised = $type->normalise($fields);
        $payload    = PanMasker::payload($normalised);
        $report     = $type->validate($payload, $candidate->fieldConfidence, $candidate->defaultConfidence);
        $field      = self::firstChange($normalised, $payload);
        if ($field !== null) {
            $report = new ValidationReport([...$report->issues, Issue::warning('CARD_NUMBER_MASKED', $field)], $report->fieldConfidence);
        }

        return [$payload, $report];
    }

    /**
     * The dotted path of the first leaf that differs between two payloads of the same shape (masking changes string
     * leaves only), or null.
     *
     * @param array<array-key, mixed> $before
     * @param array<array-key, mixed> $after
     */
    private static function firstChange(array $before, array $after, string $prefix = ''): ?string
    {
        foreach ($before as $key => $value) {
            $path = $prefix . $key;
            $new  = $after[$key] ?? null;
            if (is_array($value) && is_array($new)) {
                $inner = self::firstChange($value, $new, $path . '.');
                if ($inner !== null) {
                    return $inner;
                }
            } elseif ($value !== $new) {
                return $path;
            }
        }

        return null;
    }

    /**
     * The gate of a remote engine: kill switch, tenant opt-in, page cap, then the budget guard (skipped for engines
     * the host meters itself). Denials are audited with their reason.
     */
    private function remoteDecision(DocumentExtractorInterface $engine, DocumentTypeInterface $type, ExtractionInput $input): BudgetDecision
    {
        if (!$this->settings->remoteEnabled) {
            return BudgetDecision::deny('disabled');
        }
        if (!$this->tenantPolicy->allowsRemote($input->tenant, $engine->name())) {
            $decision = BudgetDecision::deny('tenant');
        } elseif ($input->pages > $this->settings->remoteMaxPages) {
            $decision = BudgetDecision::deny('pages');
        } elseif ($engine->meteredByHost()) {
            $decision = BudgetDecision::grant();
        } else {
            try {
                $estimate = $engine->estimate($input, $type);
                $decision = $this->budget->reserve(new BudgetRequest(
                    $input->tenant,
                    $input->documentId,
                    $input->actor,
                    $input->subjects,
                    $engine->name(),
                    $engine->kind(),
                    $engine->model($input->tenant),
                    $input->pages,
                    $estimate->inputTokens ?? 0,
                    $estimate->outputTokens ?? 0,
                ));
            } catch (Throwable $e) {
                $this->logger->warning('Document extract: the budget guard failed; the remote engine is skipped.', ['exception_class' => $e::class]);
                $decision = BudgetDecision::deny('guard_error');
            }
        }
        $this->audit->record(AuditEntry::REMOTE_CALL, $decision->granted ? AuditEntry::OUTCOME_ALLOWED : AuditEntry::OUTCOME_DENIED, $input->tenant, $input->actor, $input->documentId, $decision->reason, ['engine' => $engine->name()]);

        return $decision;
    }

    /**
     * One engine call, reported right after it returns; settles or releases the budget reservation. Null when the
     * engine declined or threw something unexpected.
     *
     * @throws EngineBudgetExceededException|EngineFailedException
     */
    private function call(DocumentExtractorInterface $engine, DocumentTypeInterface $type, ExtractionInput $input, Extraction $doc, BudgetDecision $decision): ?EngineCandidate
    {
        $usageId = $this->ids->uuid();
        $started = hrtime(true);
        try {
            $candidate = $engine->extract($input, $type);
        } catch (EngineDeclinedException) {
            $this->release($decision);
            $this->report($usageId, $started, $engine, $doc, null, new EngineUsage(), false, 'declined');

            return null;
        } catch (EngineBudgetExceededException $e) {
            $this->release($decision);
            $this->report($usageId, $started, $engine, $doc, null, new EngineUsage(), false, 'budget');

            throw $e;
        } catch (EngineFailedException $e) {
            $e->reachedProvider ? $this->settle($decision, $e->usage ?? new EngineUsage($input->pages)) : $this->release($decision);
            $this->report($usageId, $started, $engine, $doc, null, $e->usage ?? new EngineUsage(), false, $this->code($e->reason));
            $this->logger->warning('Document extract: an engine failed.', ['document_id' => $doc->id->value, 'engine' => $engine->name(), 'reason' => $e->reason, 'transient' => $e->transient]);

            throw $e;
        } catch (Throwable $e) {
            $this->settle($decision, new EngineUsage($input->pages));
            $this->report($usageId, $started, $engine, $doc, null, new EngineUsage(), false, 'error');
            $this->logger->error('Document extract: an engine threw an unexpected exception.', ['document_id' => $doc->id->value, 'engine' => $engine->name(), 'exception_class' => $e::class]);

            return null;
        }
        $this->settle($decision, $candidate->usage);
        $this->report($usageId, $started, $engine, $doc, $candidate->model, $candidate->usage, true, null);

        return $candidate;
    }

    /**
     * Dispatches the usage event of one call (a failing listener is logged, never breaks the run).
     */
    private function report(string $usageId, int|float $started, DocumentExtractorInterface $engine, Extraction $doc, ?string $model, EngineUsage $usage, bool $succeeded, ?string $failure): void
    {
        try {
            $this->events->dispatch(new ExtractionUsageRecorded(
                $usageId,
                $this->clock->now(),
                $doc->id,
                $doc->tenant,
                $doc->uploadedBy,
                $doc->attempts,
                $engine->name(),
                $engine->kind(),
                $model,
                $usage->pages,
                $usage->inputTokens,
                $usage->outputTokens,
                $usage->estimatedCostMicros,
                $usage->costCurrency,
                $usage->costEstimated,
                intdiv((int) (hrtime(true) - $started), 1000000),
                $succeeded,
                $failure,
                $engine->meteredByHost(),
                $doc->subjects,
            ));
        } catch (Throwable $e) {
            $this->logger->error('Document extract: a usage listener failed.', ['exception_class' => $e::class]);
        }
    }

    /**
     * Settles a reservation (a failing guard is logged).
     */
    private function settle(BudgetDecision $decision, EngineUsage $usage): void
    {
        if ($decision->reservationId === null) {
            return;
        }
        try {
            $this->budget->settle($decision->reservationId, $usage);
        } catch (Throwable $e) {
            $this->logger->warning('Document extract: the budget guard could not settle a reservation.', ['exception_class' => $e::class]);
        }
    }

    /**
     * Releases a reservation (a failing guard is logged).
     */
    private function release(BudgetDecision $decision): void
    {
        if ($decision->reservationId === null) {
            return;
        }
        try {
            $this->budget->release($decision->reservationId);
        } catch (Throwable $e) {
            $this->logger->warning('Document extract: the budget guard could not release a reservation.', ['exception_class' => $e::class]);
        }
    }

    /**
     * A host budget guard's reason as a bounded code (stored in `remote_skipped`, 64 characters): a code of at most
     * 64 `[a-z0-9_]` characters is kept, anything else (free text, too long) becomes `host_budget`.
     */
    private static function budgetCode(string $reason): string
    {
        return preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $reason) === 1 ? $reason : 'host_budget';
    }

    /**
     * A safe reason code (engines are trusted to give codes; anything else becomes `other`).
     */
    private function code(string $reason): string
    {
        return preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $reason) === 1 ? $reason : 'other';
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
     * @return Outcome
     */
    private function retryOrFail(Extraction $doc, string $reason): array
    {
        return $doc->attempts < $this->settings->maxAttempts
            ? ['status' => ExtractionStatus::Deferred, 'failure' => $reason]
            : ['status' => ExtractionStatus::Failed, 'failure' => $reason];
    }
}
