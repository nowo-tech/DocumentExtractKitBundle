<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Audit;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * One audit entry: who did what to which document, with which outcome and why. Ids, codes, field names and counts
 * only — never a document value, a name or a file name.
 */
final readonly class AuditEntry
{
    /** Upload (accepted or refused + reason). */
    public const UPLOAD = 'upload';

    /** Source file viewed or downloaded. */
    public const SOURCE_VIEW = 'source_view';

    /** Correction (context: field names). */
    public const CORRECT = 'correct';

    /** Approval. */
    public const APPROVE = 'approve';

    /** Rejection. */
    public const REJECT = 'reject';

    /** Link to a host record. */
    public const LINK = 'link';

    /** Unlink from a host record. */
    public const UNLINK = 'unlink';

    /** Export (context: format, table, count). */
    public const EXPORT = 'export';

    /** Erasure (context: scope). */
    public const ERASE = 'erase';

    /** Remote engine call allowed or denied (+ reason). */
    public const REMOTE_CALL = 'remote_call';

    /** Access refused by the access checker. */
    public const ACCESS = 'access';

    /** An automatic approval reopened (allowed, or denied + reason `not_reopenable`). */
    public const REOPEN = 'reopen';

    /** A three-way match proposal confirmed or rejected (0.2.1; context: related id and decision). */
    public const MATCH = 'match';

    /** Allowed / done. */
    public const OUTCOME_ALLOWED = 'allowed';

    /** Refused / denied. */
    public const OUTCOME_DENIED = 'denied';

    /** Done by the fenced auto-approval (actor: the configured system actor; context: engine and confidence). */
    public const OUTCOME_AUTOMATIC = 'automatic';

    /**
     * @param string $reason a code (`infected`, `tenant_day_calls`, `view`…) or null
     * @param array<string, list<string>|scalar|null> $context flat, content-free details
     */
    public function __construct(
        public string $action,
        public string $outcome,
        public TenantId $tenant,
        public ActorId $actor,
        public ?DocumentId $documentId = null,
        public ?string $reason = null,
        public array $context = [],
    ) {
    }

    /**
     * The entry as a flat array (logs, audit log context).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'action'      => $this->action,
            'outcome'     => $this->outcome,
            'tenant'      => $this->tenant->value,
            'actor'       => $this->actor->value,
            'document_id' => $this->documentId?->value,
            'reason'      => $this->reason,
        ] + $this->context;
    }
}
