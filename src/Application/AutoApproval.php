<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use DateInterval;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentApproved;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Port\AbstractTenantPolicy;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\IdGeneratorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantPolicyInterface;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;
use Nowo\DocumentExtractKitBundle\Domain\Type\AbstractDocumentType;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function array_key_exists;
use function count;
use function explode;
use function in_array;
use function is_array;
use function is_string;
use function method_exists;
use function preg_match;
use function preg_quote;
use function round;
use function str_contains;
use function str_replace;
use function trim;

/**
 * The fenced automatic approval (0.2.0 slice S6, Q-DX2-7 / Q-DX2-8). Off on three levels: `auto_approval.enabled`
 * (configuration only, never the database), the tenant's opt-in ({@see AbstractTenantPolicy::autoApproval()}) and the
 * document type (`auto_approval.document_types`, empty: none). A document that just reached `pending_review` is
 * approved without a person only when every condition holds:
 *
 * - the engine that read it is listed in `auto_approval.engines` (default: the bank-file parsers only; OCR and model
 *   engines must be listed by the host);
 * - its read confidence ({@see self::readConfidence()}: the mean confidence of the fields that hold a value and of the
 *   type's material fields, an empty material field counting as 0) is at least the tenant's threshold
 *   ({@see Settings::autoApprovalMinConfidence()}, 0.90..1; a failing settings provider means no auto-approval).
 *   Optional fields left empty are not counted: the document confidence counts them as 0, so a complete bank file
 *   without optional data (tax id, e-mail, running balances) stays around 0.6. The material fields
 *   ({@see AbstractDocumentType::autoApprovalFields()}: amounts, dates, IBAN, counterparty; 0.2.1, owner decision B)
 *   always count, so a sparse OCR or model reading cannot score higher than a complete one;
 * - none of the type's material fields is empty ({@see self::materialMissing()}, refusal `material_missing`, ZNV-L4):
 *   every scalar material path holds a value, and every row of a list holds each material field of its rows (an empty
 *   list is left to the type's validation). This holds whatever the read confidence;
 * - it has no issue of any severity (validation errors and warnings, and the `CARD_NUMBER_MASKED` warning of a card
 *   number masked at extraction);
 * - it is not a duplicate of an earlier upload, no party matched more than one host record, and when it is part of a
 *   split file no part of that file has an issue and no part of it is a duplicate (a re-uploaded file whose earlier
 *   upload was never split marks part 1 only: the other parts are refused too, ZNT-L4);
 * - with `auto_approval.max_total`, no amount of it is above that ceiling (`total`, `amount`, and the sum of the absolute
 *   movement amounts; an amount that is not a decimal refuses it).
 *
 * {@see self::approve()} runs inside the pipeline's write unit, right after the `pending_review` write, as a separate
 * conditional status change on that version: the pending version is never committed on its own, so no reviewer can act
 * on it, and a reviewer who acted on any other version gets `DOCX_003`. The approval is stamped `decidedAutomatically`,
 * `reviewedBy` the system actor (`auto_approval.actor`) and, unless `auto_approval.reopen_hours` is 0, `reopenUntil`.
 * {@see self::announce()} (after the commit) audits it as `approve` with outcome `automatic`, the engine, the read
 * confidence and the document confidence, and dispatches {@see DocumentApproved} with `automatic: true`. Stateless.
 */
final readonly class AutoApproval
{
    /** Default engines that may be auto-approved: the deterministic bank-file parsers. */
    public const DEFAULT_ENGINES = ['norma43', 'camt053', 'ofx', 'csv_mapping'];

    /** Default system actor of automatic decisions. */
    public const DEFAULT_ACTOR = 'system:auto-approval';

    /** Longest reopen window, hours. */
    public const MAX_REOPEN_HOURS = 720;

    /**
     * @param bool $enabled `auto_approval.enabled` (configuration only)
     * @param list<string> $documentTypes `auto_approval.document_types` (empty: none)
     * @param list<string> $engines `auto_approval.engines`
     * @param string|null $maxTotal `auto_approval.max_total`, a decimal string, or null (no ceiling)
     * @param string $actor `auto_approval.actor`, the reviewer id of automatic decisions
     * @param int $reopenHours `auto_approval.reopen_hours` (0: automatic approvals cannot be reopened)
     * @param DocumentTypeRegistry|null $types the document types, for their material fields (null: none, as in 0.2.0)
     */
    public function __construct(
        private TenantPolicyInterface $policy,
        private Settings $settings,
        private ExtractionStoreInterface $store,
        private IdGeneratorInterface $ids,
        private EventDispatcherInterface $events,
        private Auditor $audit,
        private ClockInterface $clock,
        private bool $enabled = false,
        private array $documentTypes = [],
        private array $engines = self::DEFAULT_ENGINES,
        private ?string $maxTotal = null,
        private string $actor = self::DEFAULT_ACTOR,
        private int $reopenHours = 72,
        private LoggerInterface $logger = new NullLogger(),
        private ?DocumentTypeRegistry $types = null,
    ) {
    }

    /**
     * Why the document may not be approved automatically (a static code), or null when it may.
     *
     * @param bool $groupClean whether every part of its split file is free of issues (true for an unsplit file)
     * @param bool $groupDuplicate whether any part of its split file is a duplicate of an earlier upload (ZNT-L4)
     */
    public function refusal(Extraction $doc, bool $groupClean = true, bool $groupDuplicate = false): ?string
    {
        return match (true) {
            !$this->enabled                                           => 'disabled',
            $doc->status !== ExtractionStatus::PendingReview          => 'status',
            !in_array($doc->documentType, $this->documentTypes, true) => 'document_type',
            !$this->optedIn($doc)                                     => 'tenant',
            !in_array($doc->engine, $this->engines, true)             => 'engine',
            $doc->issues !== []                                       => 'issues',
            !$groupClean                                              => 'split_group',
            $doc->duplicateOf instanceof DocumentId                   => 'duplicate',
            $groupDuplicate                                           => 'split_duplicate',
            self::ambiguous($doc)                                     => 'ambiguous_party',
            self::materialMissing($doc, $this->materialFields($doc))  => 'material_missing',
            default                                                   => $this->confidenceOrAmount($doc),
        };
    }

    /**
     * Approves every part that may be approved automatically. Runs inside the caller's write unit, on parts it just
     * wrote as `pending_review`; each approval is conditional on that version. Returns the approved versions (none when
     * auto-approval is off or a write lost).
     *
     * @param list<Extraction> $parts the uploaded document first, then the further documents of a split file
     *
     * @return list<Extraction>
     */
    public function approve(array $parts): array
    {
        if (!$this->enabled) {
            return [];
        }
        $clean     = true;
        $duplicate = false;
        foreach ($parts as $part) {
            $clean     = $clean && $part->issues === [];
            $duplicate = $duplicate || $part->duplicateOf instanceof DocumentId;
        }
        $now = $this->clock->now();
        // @igor-ignore - $now is a DateTimeImmutable from the clock: add() returns a new instance, nothing shared is changed.
        $until    = $this->reopenHours > 0 ? $now->add(new DateInterval('PT' . $this->reopenHours . 'H')) : null;
        $approved = [];
        foreach ($parts as $part) {
            if ($this->refusal($part, $clean, $duplicate) !== null) {
                continue;
            }
            $next = ExtractionChanges::apply($part, [
                'status'               => ExtractionStatus::Approved,
                'reviewedBy'           => new ActorId($this->actor),
                'reviewedAt'           => $now,
                'decidedAutomatically' => true,
                'reopenUntil'          => $until,
                'sourcePurgeAfter'     => $this->settings->sourcePurgeAfter($part->tenant, $now),
                'dataPurgeAfter'       => $this->settings->dataPurgeAfter($part->tenant, $part->documentType, ExtractionStatus::Approved, $now),
            ], $now);
            if ($this->store->update($next, $part->version)) {
                $approved[] = $next;
            }
        }

        return $approved;
    }

    /**
     * After the commit: audits each automatic approval (`approve`, outcome `automatic`, engine and confidence) and
     * dispatches {@see DocumentApproved} with `automatic: true`.
     *
     * @param list<Extraction> $approved
     */
    public function announce(array $approved): void
    {
        foreach ($approved as $doc) {
            $this->audit->record(AuditEntry::APPROVE, AuditEntry::OUTCOME_AUTOMATIC, $doc->tenant, new ActorId($this->actor), $doc->id, null, ['engine' => $doc->engine, 'confidence' => self::readConfidence($doc, $this->materialFields($doc)), 'document_confidence' => $doc->confidence]);
            $this->events->dispatch(new DocumentApproved($this->ids->uuid(), $this->clock->now(), $doc->id, $doc->tenant, $doc->version, $doc->documentType, new ActorId($this->actor), $doc->subjects, true));
            $this->logger->info('Document extract: approved automatically.', ['document_id' => $doc->id->value, 'engine' => $doc->engine]);
        }
    }

    /**
     * Whether the tenant opted in for the type (a policy without the method, or a failing one: no).
     */
    private function optedIn(Extraction $doc): bool
    {
        if (!method_exists($this->policy, 'autoApproval')) {
            return false;
        }
        try {
            return $this->policy->autoApproval($doc->tenant, $doc->documentType) === true;
        } catch (Throwable $e) {
            $this->logger->warning('Document extract: the tenant policy failed; no automatic approval.', ['exception_class' => $e::class]);

            return false;
        }
    }

    /**
     * Whether a party matched more than one host record.
     */
    private static function ambiguous(Extraction $doc): bool
    {
        foreach ($doc->partyMatches as $candidates) {
            if (count($candidates) > 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The material fields of the document's type ({@see AbstractDocumentType::autoApprovalFields()}; none for a type
     * that does not extend the abstract type or is not registered).
     *
     * @return list<string>
     */
    private function materialFields(Extraction $doc): array
    {
        $type = $this->types?->get($doc->documentType);

        return $type instanceof AbstractDocumentType ? $type->autoApprovalFields() : [];
    }

    /**
     * The read confidence (three decimals): the mean confidence of every `fieldConfidence` path whose value in the
     * payload is not null, and of every material field (`$material`, `lines.*.amount` standing for each row) that is
     * empty, counted as 0. Optional fields left empty are not counted. A scalar material path missing from the field
     * confidence counts as 0 when the payload has no value for it. Null when nothing is counted.
     *
     * @param list<string> $material
     */
    public static function readConfidence(Extraction $doc, array $material = []): ?float
    {
        $patterns = [];
        foreach ($material as $path) {
            $patterns[] = '/\A' . str_replace('\\*', '\d{1,5}', preg_quote($path, '/')) . '\z/D';
        }
        $sum = 0.0;
        $n   = 0;
        foreach ($doc->fieldConfidence as $path => $confidence) {
            if (self::valueAt($doc->payload, $path) !== null) {
                $sum += $confidence;
                ++$n;
            } elseif (self::matchesAny($path, $patterns)) {
                ++$n;
            }
        }
        foreach ($material as $path) {
            if (!str_contains($path, '*') && !array_key_exists($path, $doc->fieldConfidence) && self::valueAt($doc->payload, $path) === null) {
                ++$n;
            }
        }

        return $n === 0 ? null : round($sum / $n, 3);
    }

    /**
     * Whether a material field is empty (null, or a string of spaces only): a scalar path (`total`, `issuer.name`) with
     * no value, or a row of a list (`lines.*.quantity`) without that field. A list with no rows is not counted here
     * (the type's validation refuses a document that needs rows).
     *
     * @param list<string> $material
     */
    public static function materialMissing(Extraction $doc, array $material): bool
    {
        foreach ($material as $path) {
            if (!str_contains($path, '.*.')) {
                if (self::isEmpty(self::valueAt($doc->payload, $path))) {
                    return true;
                }
                continue;
            }
            [$list, $field] = explode('.*.', $path, 2);
            $rows           = self::valueAt($doc->payload, $list);
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (self::isEmpty(is_array($row) ? self::valueAt($row, $field) : null)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a value is empty: null, or a string of spaces only.
     */
    private static function isEmpty(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    /**
     * The value at a dotted path of the payload, or null.
     *
     * @param array<array-key, mixed> $payload
     */
    private static function valueAt(array $payload, string $path): mixed
    {
        $value = $payload;
        foreach (explode('.', $path) as $key) {
            $value = is_array($value) && array_key_exists($key, $value) ? $value[$key] : null;
        }

        return $value;
    }

    /**
     * Whether a path matches one of the patterns.
     *
     * @param list<string> $patterns
     */
    private static function matchesAny(string $path, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The confidence and amount conditions: `settings` (the threshold is unknown), `confidence`, `amount`, or null.
     */
    private function confidenceOrAmount(Extraction $doc): ?string
    {
        $min = $this->settings->autoApprovalMinConfidence($doc->tenant);
        if ($min === null) {
            return 'settings';
        }
        $read = self::readConfidence($doc, $this->materialFields($doc));
        if ($read === null || $read < $min) {
            return 'confidence';
        }

        if ($this->maxTotal === null) {
            return null;
        }
        try {
            return $this->withinCeiling($doc->payload, Decimal::of($this->maxTotal)) ? null : 'amount';
        } catch (Throwable) {
            // An amount beyond the decimal range: never approved automatically.
            return 'amount';
        }
    }

    /**
     * Whether `total`, `amount` and the sum of the absolute movement amounts are all within the ceiling (an amount
     * that is not a canonical decimal is not).
     *
     * @param array<string, mixed> $payload
     */
    private function withinCeiling(array $payload, Decimal $ceiling): bool
    {
        $amounts = [];
        foreach (['total', 'amount'] as $field) {
            if (isset($payload[$field])) {
                $amounts[] = $payload[$field];
            }
        }
        $moved = Decimal::zero();
        foreach (is_array($payload['movements'] ?? null) ? $payload['movements'] : [] as $movement) {
            $value = is_array($movement) ? ($movement['amount'] ?? null) : null;
            if (!is_string($value) || !Decimal::isCanonical($value)) {
                return false;
            }
            $amount = Decimal::of($value);
            $moved  = $moved->plus($amount->isNegative() ? $amount->negate() : $amount);
        }
        foreach ($amounts as $value) {
            if (!is_string($value) || !Decimal::isCanonical($value)) {
                return false;
            }
            $amount = Decimal::of($value);
            if (($amount->isNegative() ? $amount->negate() : $amount)->units > $ceiling->units) {
                return false;
            }
        }

        return $moved->units <= $ceiling->units;
    }
}
