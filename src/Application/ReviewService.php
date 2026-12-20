<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentApproved;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentCorrected;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentRejected;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentReopened;
use Nowo\DocumentExtractKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExtractionNotFoundException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\InvalidReviewDataException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\StaleExtractionException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\IdGeneratorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\SubjectAccessInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Support\PanMasker;
use Nowo\DocumentExtractKitBundle\Domain\Type\AbstractDocumentType;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_slice;
use function array_splice;
use function array_values;
use function count;
use function ctype_digit;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_scalar;
use function preg_match;
use function preg_quote;
use function strlen;

/**
 * Human review: correct fields, add, change, move and remove rows of the lists a type opens to editing (lines, taxes,
 * movements), approve, reject, reopen an automatic approval, link to and unlink from host records. Each action names the version the reviewer saw;
 * when the extraction changed since (another reviewer, a re-run), nothing is written and
 * {@see StaleExtractionException} tells the reviewer to reload, so two reviewers never overwrite each other (a row is
 * addressed by its position, which is only meaningful at that version). Corrections are normalised and validated again
 * as a whole; a corrected field gets confidence 1 and the confidence of the other rows follows them when rows shift. A
 * decision starts the retention of the source file and of the extracted data. Every action is audited (field names or
 * row counts only, never values); events follow the commit. With {@see ThreeWayMatcher} on, every write brings the
 * three-way match proposals of the document up to date in the same write unit (a rejected document drops out).
 */
final readonly class ReviewService
{
    /** Longest corrected value. */
    public const MAX_VALUE = 500;

    /**
     * Collaborators.
     */
    public function __construct(
        private ExtractionStoreInterface $store,
        private DocumentTypeRegistry $types,
        private PartyMatcher $parties,
        private Settings $settings,
        private SubjectAccessInterface $subjects,
        private IdGeneratorInterface $ids,
        private WriteRunnerInterface $writer,
        private EventDispatcherInterface $events,
        private Auditor $audit,
        private ClockInterface $clock,
        private ?ThreeWayMatcher $matcher = null,
    ) {
    }

    /**
     * Applies corrections (`field path => new value`, null to clear) to an extraction pending review. Corrected
     * fields get confidence 1; the document is normalised and validated again and its parties matched again.
     *
     * @param array<string, string|null> $changes
     *
     * @throws ExtractionNotFoundException|InvalidReviewDataException|StaleExtractionException
     */
    public function correct(TenantId $tenant, DocumentId $id, int $version, ActorId $actor, array $changes): Extraction
    {
        $current = $this->reviewable($tenant, $id, $version);
        $type    = $this->type($current);
        $payload = $current->payload;
        $refused = [];
        foreach ($changes as $path => $value) {
            if (!$this->editable($type, $path) || ($value !== null && strlen($value) > self::MAX_VALUE) || !$this->set($payload, explode('.', $path), $value)) {
                $refused[] = $path;
            }
        }
        if ($refused !== []) {
            throw new InvalidReviewDataException($refused);
        }
        $normalised = PanMasker::payload($type->normalise($payload));
        $confidence = $current->fieldConfidence;
        foreach ($changes as $path => $value) {
            $confidence[$path] = 1.0;
        }
        $report = $type->validate($normalised, $confidence, 0.5);
        $next   = ExtractionChanges::apply($current, [
            'payload'         => $normalised,
            'issues'          => $report->issues,
            'fieldConfidence' => $report->fieldConfidence,
            'confidence'      => $report->confidence(),
            'partyMatches'    => $this->parties->match($tenant, $current->uploadedBy, $type, $normalised),
            'reviewedBy'      => $actor,
        ], $this->clock->now());
        $this->save($next, $current->version);
        $this->audit->record(AuditEntry::CORRECT, AuditEntry::OUTCOME_ALLOWED, $tenant, $actor, $id, null, ['fields' => array_keys($changes)]);
        $this->events->dispatch(new DocumentCorrected($this->ids->uuid(), $this->clock->now(), $id, $tenant, $next->version, $next->documentType, $actor, $next->subjects, count($changes)));

        return $next;
    }

    /**
     * The row lists of a type a reviewer may edit: `collection => [max rows, row fields]` (from
     * {@see AbstractDocumentType::editableCollections()} and the `<collection>.*.<field>` editable paths). Empty for a
     * type that does not extend the abstract type.
     *
     * @return array<string, array{max: int, fields: list<string>}>
     */
    public function collections(DocumentTypeInterface $type): array
    {
        if (!$type instanceof AbstractDocumentType) {
            return [];
        }
        $out = [];
        foreach ($type->editableCollections() as $collection => $max) {
            $fields  = [];
            $pattern = '/\A' . preg_quote($collection, '/') . '\.\*\.([a-z][a-z0-9_]{0,63})\z/D';
            foreach ($type->editableFields() as $path) {
                if (preg_match($pattern, $path, $m) === 1) {
                    $fields[] = $m[1];
                }
            }
            if ($fields !== [] && $max > 0) {
                $out[$collection] = ['max' => $max, 'fields' => $fields];
            }
        }

        return $out;
    }

    /**
     * Adds a row to a list (`values`: row field => value, null or missing for empty) at `position` (0-based; null: at
     * the end). The list must be editable and below its maximum, and at least one value must be given. The new row's
     * fields get confidence 1.
     *
     * @param array<string, string|null> $values
     *
     * @throws ExtractionNotFoundException|InvalidReviewDataException|StaleExtractionException
     */
    public function addRow(TenantId $tenant, DocumentId $id, int $version, ActorId $actor, string $collection, array $values, ?int $position = null): Extraction
    {
        $current = $this->reviewable($tenant, $id, $version);
        $type    = $this->type($current);
        $spec    = $this->collection($type, $collection);
        $rows    = self::rows($current->payload, $collection);
        $at      = $position ?? count($rows);
        $row     = $this->rowValues($collection, $spec['fields'], $values);
        if (count($rows) >= $spec['max'] || $at < 0 || $at > count($rows) || array_filter($row, static fn (?string $v): bool => $v !== null) === []) {
            throw new InvalidReviewDataException([$collection]);
        }
        array_splice($rows, $at, 0, [$row]);
        $confidence = self::remap($current->fieldConfidence, $collection, static fn (int $i): int => $i < $at ? $i : $i + 1);
        foreach ($row as $field => $value) {
            if ($value !== null) {
                $confidence["{$collection}.{$at}.{$field}"] = 1.0;
            }
        }

        return $this->rewrite($current, $type, $actor, $collection, $rows, $confidence, 1, 0, 0);
    }

    /**
     * Changes a row of a list (`values`: row field => new value, null to clear; fields left out keep their value) and,
     * with `position` (0-based), moves it there. Changed fields get confidence 1. Nothing is written when nothing changes.
     *
     * @param array<string, string|null> $values
     *
     * @throws ExtractionNotFoundException|InvalidReviewDataException|StaleExtractionException
     */
    public function editRow(TenantId $tenant, DocumentId $id, int $version, ActorId $actor, string $collection, int $index, array $values, ?int $position = null): Extraction
    {
        $current = $this->reviewable($tenant, $id, $version);
        $type    = $this->type($current);
        $spec    = $this->collection($type, $collection);
        $rows    = self::rows($current->payload, $collection);
        $to      = $position ?? $index;
        if (!isset($rows[$index]) || $to < 0 || $to >= count($rows)) {
            throw new InvalidReviewDataException([$collection]);
        }
        $this->rowValues($collection, $spec['fields'], $values);
        $row     = is_array($rows[$index]) ? $rows[$index] : [];
        $changed = [];
        foreach ($values as $field => $value) {
            $old = $row[$field] ?? null;
            if ($value !== (is_scalar($old) ? (string) $old : null)) {
                $row[$field] = $value;
                $changed[]   = $field;
            }
        }
        if ($changed === [] && $to === $index) {
            return $current;
        }
        array_splice($rows, $index, 1);
        array_splice($rows, $to, 0, [$row]);
        $confidence = self::remap($current->fieldConfidence, $collection, static fn (int $i): int => match (true) {
            $i === $index            => $to,
            $i > $index && $i <= $to => $i - 1,
            $i < $index && $i >= $to => $i + 1,
            default                  => $i,
        });
        foreach ($changed as $field) {
            $confidence["{$collection}.{$to}.{$field}"] = 1.0;
        }

        return $this->rewrite($current, $type, $actor, $collection, $rows, $confidence, 0, 0, 1);
    }

    /**
     * Removes a row of a list; the rows after it move up.
     *
     * @throws ExtractionNotFoundException|InvalidReviewDataException|StaleExtractionException
     */
    public function removeRow(TenantId $tenant, DocumentId $id, int $version, ActorId $actor, string $collection, int $index): Extraction
    {
        $current = $this->reviewable($tenant, $id, $version);
        $type    = $this->type($current);
        $this->collection($type, $collection);
        $rows = self::rows($current->payload, $collection);
        if (!isset($rows[$index])) {
            throw new InvalidReviewDataException([$collection]);
        }
        array_splice($rows, $index, 1);
        $confidence = self::remap($current->fieldConfidence, $collection, static fn (int $i): ?int => $i === $index ? null : ($i > $index ? $i - 1 : $i));

        return $this->rewrite($current, $type, $actor, $collection, $rows, $confidence, 0, 1, 0);
    }

    /**
     * Approves an extraction pending review; {@see DocumentApproved} follows the commit.
     *
     * @throws ExtractionNotFoundException|StaleExtractionException
     */
    public function approve(TenantId $tenant, DocumentId $id, int $version, ActorId $actor): Extraction
    {
        $next = $this->decide($tenant, $id, $version, $actor, ExtractionStatus::Approved);
        $this->audit->record(AuditEntry::APPROVE, AuditEntry::OUTCOME_ALLOWED, $tenant, $actor, $id);
        $this->events->dispatch(new DocumentApproved($this->ids->uuid(), $this->clock->now(), $id, $tenant, $next->version, $next->documentType, $actor, $next->subjects));

        return $next;
    }

    /**
     * Rejects an extraction pending review; {@see DocumentRejected} follows the commit.
     *
     * @throws ExtractionNotFoundException|StaleExtractionException
     */
    public function reject(TenantId $tenant, DocumentId $id, int $version, ActorId $actor): Extraction
    {
        $next = $this->decide($tenant, $id, $version, $actor, ExtractionStatus::Rejected);
        $this->audit->record(AuditEntry::REJECT, AuditEntry::OUTCOME_ALLOWED, $tenant, $actor, $id);
        $this->events->dispatch(new DocumentRejected($this->ids->uuid(), $this->clock->now(), $id, $tenant, $next->version, $next->documentType, $actor, $next->subjects));

        return $next;
    }

    /**
     * Reopens an automatic approval (Q-DX2-8) at that version: only a document approved by the auto-approval, while
     * its `reopenUntil` window is open and its data not purged; manual decisions stay final. The document goes back to
     * `pending_review` (no reviewer, not automatic, the unreviewed retention again), is audited as `reopen` and
     * {@see DocumentReopened} follows the commit so the host can undo what it did on the approval. A refused reopen is
     * audited as denied (`not_reopenable`). The caller checks the actor may approve the document.
     *
     * @throws ExtractionNotFoundException|InvalidReviewDataException|StaleExtractionException
     */
    public function reopen(TenantId $tenant, DocumentId $id, int $version, ActorId $actor): Extraction
    {
        $current = $this->store->findForTenant($tenant, $id) ?? throw new ExtractionNotFoundException();
        if ($current->version !== $version) {
            throw new StaleExtractionException();
        }
        $now = $this->clock->now();
        if (!$current->isReopenable($now)) {
            $this->audit->record(AuditEntry::REOPEN, AuditEntry::OUTCOME_DENIED, $tenant, $actor, $id, 'not_reopenable');

            throw new InvalidReviewDataException(['status']);
        }
        $expires = $this->settings->reviewExpiresAfter($tenant, $now);
        $next    = ExtractionChanges::apply($current, [
            'status'               => ExtractionStatus::PendingReview,
            'reviewedBy'           => null,
            'reviewedAt'           => null,
            'decidedAutomatically' => false,
            'reopenUntil'          => null,
            'sourcePurgeAfter'     => $expires,
            'dataPurgeAfter'       => $expires,
        ], $now);
        $this->save($next, $current->version);
        $this->audit->record(AuditEntry::REOPEN, AuditEntry::OUTCOME_ALLOWED, $tenant, $actor, $id, null, ['approved_version' => $current->version]);
        $this->events->dispatch(new DocumentReopened($this->ids->uuid(), $this->clock->now(), $id, $tenant, $next->version, $next->documentType, $actor, $current->version, $next->subjects));

        return $next;
    }

    /**
     * Links the extraction to a host record (any status but erased data; versioned). Linking an already linked
     * record changes nothing.
     *
     * @throws ExtractionNotFoundException|InvalidReviewDataException|StaleExtractionException
     */
    public function linkSubject(TenantId $tenant, DocumentId $id, int $version, ActorId $actor, SubjectRef $subject): Extraction
    {
        $current = $this->versioned($tenant, $id, $version);
        if ($current->hasSubject($subject)) {
            return $current;
        }
        if (!$this->subjects->canLink($actor, $tenant, $subject)) {
            $this->audit->record(AuditEntry::LINK, AuditEntry::OUTCOME_DENIED, $tenant, $actor, $id, 'subject', ['subject_type' => $subject->type]);

            throw new InvalidReviewDataException(['subject']);
        }
        if (count($current->subjects) >= $this->settings->maxSubjects) {
            throw new InvalidReviewDataException(['subject']);
        }
        $next = ExtractionChanges::apply($current, ['subjects' => [...$current->subjects, $subject]], $this->clock->now());
        $this->save($next, $current->version);
        $this->audit->record(AuditEntry::LINK, AuditEntry::OUTCOME_ALLOWED, $tenant, $actor, $id, null, ['subject_type' => $subject->type, 'subject_id' => $subject->id]);

        return $next;
    }

    /**
     * Unlinks the extraction from a host record (versioned) and drops the record from the party candidates. Unlinking
     * a record that is not linked changes nothing. The actor must be allowed to link that record (the same right).
     *
     * @throws AccessDeniedException|ExtractionNotFoundException|StaleExtractionException
     */
    public function unlinkSubject(TenantId $tenant, DocumentId $id, int $version, ActorId $actor, SubjectRef $subject): Extraction
    {
        $current = $this->versioned($tenant, $id, $version);
        if (!$current->hasSubject($subject)) {
            return $current;
        }
        if (!$this->subjects->canLink($actor, $tenant, $subject)) {
            $this->audit->record(AuditEntry::UNLINK, AuditEntry::OUTCOME_DENIED, $tenant, $actor, $id, 'subject', ['subject_type' => $subject->type]);

            throw new AccessDeniedException();
        }
        $next = ExtractionChanges::apply($current, [
            'subjects'     => array_values(array_filter($current->subjects, static fn (SubjectRef $s): bool => !$s->equals($subject))),
            'partyMatches' => PartyMatcher::without($current->partyMatches, $subject),
        ], $this->clock->now());
        $this->save($next, $current->version);
        $this->audit->record(AuditEntry::UNLINK, AuditEntry::OUTCOME_ALLOWED, $tenant, $actor, $id, null, ['subject_type' => $subject->type, 'subject_id' => $subject->id]);

        return $next;
    }

    /**
     * Writes a row change: the whole payload normalised and validated again, the next version saved (the store rewrites
     * the line / movement rows in the same write unit), the correction audited with counts and the event dispatched.
     *
     * @param list<mixed> $rows
     * @param array<string, float> $confidence
     */
    private function rewrite(Extraction $current, DocumentTypeInterface $type, ActorId $actor, string $collection, array $rows, array $confidence, int $added, int $removed, int $changed): Extraction
    {
        $payload              = $current->payload;
        $payload[$collection] = $rows;
        $normalised           = PanMasker::payload($type->normalise($payload));
        $report               = $type->validate($normalised, $confidence, 0.5);
        $next                 = ExtractionChanges::apply($current, [
            'payload'         => $normalised,
            'issues'          => $report->issues,
            'fieldConfidence' => $report->fieldConfidence,
            'confidence'      => $report->confidence(),
            'reviewedBy'      => $actor,
        ], $this->clock->now());
        $this->save($next, $current->version);
        $this->audit->record(AuditEntry::CORRECT, AuditEntry::OUTCOME_ALLOWED, $current->tenant, $actor, $current->id, null, ['collection' => $collection, 'rows_added' => $added, 'rows_removed' => $removed, 'rows_changed' => $changed]);
        $this->events->dispatch(new DocumentCorrected($this->ids->uuid(), $this->clock->now(), $current->id, $current->tenant, $next->version, $next->documentType, $actor, $next->subjects, 0, $collection, $added, $removed, $changed));

        return $next;
    }

    /**
     * The editable row list of a type, or a refusal naming it.
     *
     * @return array{max: int, fields: list<string>}
     */
    private function collection(DocumentTypeInterface $type, string $collection): array
    {
        return $this->collections($type)[$collection] ?? throw new InvalidReviewDataException([$collection]);
    }

    /**
     * Every field of a row (missing ones null) after checking the submitted names and lengths.
     *
     * @param list<string> $fields
     * @param array<string, string|null> $values
     *
     * @return array<string, string|null>
     */
    private function rowValues(string $collection, array $fields, array $values): array
    {
        $refused = [];
        foreach ($values as $field => $value) {
            if (!in_array($field, $fields, true) || ($value !== null && strlen($value) > self::MAX_VALUE)) {
                $refused[] = "{$collection}.*.{$field}";
            }
        }
        if ($refused !== []) {
            throw new InvalidReviewDataException($refused);
        }
        $row = [];
        foreach ($fields as $field) {
            $row[$field] = $values[$field] ?? null;
        }

        return $row;
    }

    /**
     * The rows of a list of the payload (or none).
     *
     * @param array<string, mixed> $payload
     *
     * @return list<mixed>
     */
    private static function rows(array $payload, string $collection): array
    {
        return is_array($payload[$collection] ?? null) ? array_values($payload[$collection]) : [];
    }

    /**
     * The field confidence with the rows of a list renumbered (`$map`: old index => new index, null to drop).
     *
     * @param array<string, float> $confidence
     * @param callable(int): ?int $map
     *
     * @return array<string, float>
     */
    private static function remap(array $confidence, string $collection, callable $map): array
    {
        $out     = [];
        $pattern = '/\A' . preg_quote($collection, '/') . '\.(\d{1,5})(\..+)?\z/sD';
        foreach ($confidence as $path => $value) {
            if (preg_match($pattern, $path, $m) !== 1) {
                $out[$path] = $value;
                continue;
            }
            $to = $map((int) $m[1]);
            if ($to !== null) {
                $out[$collection . '.' . $to . ($m[2] ?? '')] = $value;
            }
        }

        return $out;
    }

    /**
     * Records a decision with the retention dates it starts.
     */
    private function decide(TenantId $tenant, DocumentId $id, int $version, ActorId $actor, ExtractionStatus $status): Extraction
    {
        $current = $this->reviewable($tenant, $id, $version);
        $now     = $this->clock->now();
        $next    = ExtractionChanges::apply($current, [
            'status'           => $status,
            'reviewedBy'       => $actor,
            'reviewedAt'       => $now,
            'sourcePurgeAfter' => $this->settings->sourcePurgeAfter($tenant, $now),
            'dataPurgeAfter'   => $this->settings->dataPurgeAfter($tenant, $current->documentType, $status, $now),
        ], $now);
        $this->save($next, $current->version);

        return $next;
    }

    /**
     * The extraction at that version (any status; not after its data was purged).
     */
    private function versioned(TenantId $tenant, DocumentId $id, int $version): Extraction
    {
        $current = $this->store->findForTenant($tenant, $id) ?? throw new ExtractionNotFoundException();
        if ($current->version !== $version || $current->isDataPurged()) {
            throw new StaleExtractionException();
        }

        return $current;
    }

    /**
     * The extraction when it is pending review at that version.
     */
    private function reviewable(TenantId $tenant, DocumentId $id, int $version): Extraction
    {
        $current = $this->store->findForTenant($tenant, $id);
        if (!$current instanceof Extraction) {
            throw new ExtractionNotFoundException();
        }
        if ($current->version !== $version || !$current->status->isReviewable()) {
            throw new StaleExtractionException();
        }

        return $current;
    }

    /**
     * Writes the next version or reports the lost race.
     */
    private function save(Extraction $next, int $expected): void
    {
        if (!$this->writer->write(fn (): bool => $this->updateAndMatch($next, $expected))) {
            throw new StaleExtractionException();
        }
    }

    /**
     * The conditional update of a review write; the three-way match proposals (0.2.1) follow it in the same write unit.
     */
    private function updateAndMatch(Extraction $next, int $expected): bool
    {
        if (!$this->store->update($next, $expected)) {
            return false;
        }
        $this->matcher?->refresh($next);

        return true;
    }

    /**
     * The type of a stored extraction.
     */
    private function type(Extraction $extraction): DocumentTypeInterface
    {
        $type = $this->types->get($extraction->documentType);
        if (!$type instanceof DocumentTypeInterface) {
            throw new InvalidReviewDataException();
        }

        return $type;
    }

    /**
     * Whether the type lets reviewers edit the path (`lines.3.amount` matches `lines.*.amount`).
     */
    private function editable(DocumentTypeInterface $type, string $path): bool
    {
        $parts = explode('.', $path);
        foreach ($parts as $i => $part) {
            if (ctype_digit($part) && strlen($part) <= 4) {
                $parts[$i] = '*';
            }
        }

        return in_array(implode('.', $parts), $type->editableFields(), true);
    }

    /**
     * Sets a value at a path of existing containers (a list index must exist); false when the path does not exist.
     *
     * @param array<array-key, mixed> $data
     * @param list<string> $path
     */
    private function set(array &$data, array $path, ?string $value): bool
    {
        $key = $path[0];
        if (count($path) === 1) {
            if (!array_key_exists($key, $data) || is_array($data[$key])) {
                return false;
            }
            $data[$key] = $value;

            return true;
        }
        if (!isset($data[$key]) || !is_array($data[$key])) {
            return false;
        }
        $child      = $data[$key];
        $ok         = $this->set($child, array_slice($path, 1), $value);
        $data[$key] = $child;

        return $ok;
    }
}
