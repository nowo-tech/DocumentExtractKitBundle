<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentApproved;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentRejected;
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
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_slice;
use function array_values;
use function count;
use function ctype_digit;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function strlen;

/**
 * Human review: correct fields, approve, reject, link to and unlink from host records. Each action names the version
 * the reviewer saw; when the extraction changed since (another reviewer, a re-run), nothing is written and
 * {@see StaleExtractionException} tells the reviewer to reload. Corrections are normalised and validated again; a
 * corrected field gets confidence 1. A decision starts the retention of the source file and of the extracted data.
 * Every action is audited (field names only); events follow the commit.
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
        $normalised = $type->normalise($payload);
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

        return $next;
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
        if (!$this->writer->write(fn (): bool => $this->store->update($next, $expected))) {
            throw new StaleExtractionException();
        }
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
