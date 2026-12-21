<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Model;

use DateTimeImmutable;

use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function strcmp;

/**
 * A proposed link between two extractions of one tenant (0.2.1 three-way match: invoice ↔ purchase order ↔ delivery
 * note), stored once per pair with the lower id first. `issues` are the differences the matcher found, each a static
 * code (`quantity_mismatch`, `price_mismatch`, `not_delivered`, `not_ordered`) with the 0-based line of the first
 * document (`line`) and of the second (`related_line`) it is about; never a value. A proposal is only a suggestion:
 * the reviewer confirms or rejects it ({@see MatchDecision}); nothing is approved or linked to host records.
 *
 * @phpstan-type MatchIssue array{code: string, line: int|null, related_line: int|null}
 */
final readonly class ThreeWayMatch
{
    /** The issue codes. */
    public const ISSUE_CODES = ['quantity_mismatch', 'price_mismatch', 'not_delivered', 'not_ordered', 'too_many_lines'];

    /** @var list<MatchIssue> */
    public array $issues;

    /**
     * @param DocumentId $extractionId the lower id of the pair
     * @param DocumentId $relatedId the higher id of the pair
     * @param list<MatchIssue> $issues
     */
    public function __construct(
        public TenantId $tenant,
        public DocumentId $extractionId,
        public DocumentId $relatedId,
        public string $extractionType,
        public string $relatedType,
        public MatchDecision $decision,
        array $issues,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public ?DateTimeImmutable $decidedAt = null,
    ) {
        $this->issues = $issues;
    }

    /**
     * A proposal for two documents in either order (stored with the lower id first, its issues turned with it).
     *
     * @param list<MatchIssue> $issues from the point of view of `$a`
     */
    public static function pair(TenantId $tenant, DocumentId $a, string $aType, DocumentId $b, string $bType, array $issues, DateTimeImmutable $now): self
    {
        if (strcmp($a->value, $b->value) <= 0) {
            return new self($tenant, $a, $b, $aType, $bType, MatchDecision::Proposed, $issues, $now, $now);
        }

        return new self($tenant, $b, $a, $bType, $aType, MatchDecision::Proposed, self::turned($issues), $now, $now);
    }

    /**
     * The key of the pair of two ids (either order).
     */
    public static function keyOf(DocumentId $a, DocumentId $b): string
    {
        return strcmp($a->value, $b->value) <= 0 ? $a->value . '|' . $b->value : $b->value . '|' . $a->value;
    }

    /**
     * The key of this pair.
     */
    public function key(): string
    {
        return self::keyOf($this->extractionId, $this->relatedId);
    }

    /**
     * The other document of the pair.
     */
    public function other(DocumentId $id): DocumentId
    {
        return $id->value === $this->extractionId->value ? $this->relatedId : $this->extractionId;
    }

    /**
     * The document type of the other document of the pair.
     */
    public function otherType(DocumentId $id): string
    {
        return $id->value === $this->extractionId->value ? $this->relatedType : $this->extractionType;
    }

    /**
     * The issues from the point of view of `$id` (`line` is a line of `$id`, `related_line` one of the other).
     *
     * @return list<MatchIssue>
     */
    public function issuesFor(DocumentId $id): array
    {
        return $id->value === $this->extractionId->value ? $this->issues : self::turned($this->issues);
    }

    /**
     * The same pair with newer issues, keeping the decision.
     *
     * @param list<MatchIssue> $issues
     */
    public function withIssues(array $issues, DateTimeImmutable $now): self
    {
        return new self($this->tenant, $this->extractionId, $this->relatedId, $this->extractionType, $this->relatedType, $this->decision, $issues, $this->createdAt, $now, $this->decidedAt);
    }

    /**
     * The same pair with the reviewer's decision (who decided is in the audit trail only, so actor erasure has nothing
     * to rewrite here).
     */
    public function decided(MatchDecision $decision, DateTimeImmutable $now): self
    {
        return new self($this->tenant, $this->extractionId, $this->relatedId, $this->extractionType, $this->relatedType, $decision, $this->issues, $this->createdAt, $now, $now);
    }

    /**
     * The issues of a stored list (unknown codes and malformed entries are dropped).
     *
     * @return list<MatchIssue>
     */
    public static function issuesFromArray(mixed $data): array
    {
        $out = [];
        foreach (is_array($data) ? $data : [] as $issue) {
            if (!is_array($issue) || !is_string($issue['code'] ?? null) || !in_array($issue['code'], self::ISSUE_CODES, true)) {
                continue;
            }
            $out[] = [
                'code'         => $issue['code'],
                'line'         => is_int($issue['line'] ?? null) ? $issue['line'] : null,
                'related_line' => is_int($issue['related_line'] ?? null) ? $issue['related_line'] : null,
            ];
        }

        return $out;
    }

    /**
     * Issues seen from the other document.
     *
     * @param list<MatchIssue> $issues
     *
     * @return list<MatchIssue>
     */
    private static function turned(array $issues): array
    {
        $out = [];
        foreach ($issues as $issue) {
            $out[] = ['code' => $issue['code'], 'line' => $issue['related_line'], 'related_line' => $issue['line']];
        }

        return $out;
    }
}
