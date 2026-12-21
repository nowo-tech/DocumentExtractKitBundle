<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\ThreeWayMatch;
use Nowo\DocumentExtractKitBundle\Domain\Port\SubjectAccessInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use stdClass;

use function array_map;
use function round;

use const DATE_ATOM;

/**
 * The array shapes of the REST API (`<api prefix>/document-extract/v1`), shared by the API controller and the OpenAPI
 * contract tests. UI-free: no translation, no URL, no HTML. Linked host records are labelled by the host for the
 * viewer and left out when the viewer may not see them (as on the review page). Stateless.
 */
final readonly class ApiDocumentPresenter
{
    /**
     * Collaborators.
     */
    public function __construct(private SubjectAccessInterface $subjects)
    {
    }

    /**
     * The list item: id and status only.
     *
     * @return array{id: string, status: string}
     */
    public function summary(Extraction $extraction): array
    {
        return ['id' => $extraction->id->value, 'status' => $extraction->status->value];
    }

    /**
     * The answer of an upload.
     *
     * @return array{id: string, status: string, version: int}
     */
    public function created(Extraction $extraction): array
    {
        return ['id' => $extraction->id->value, 'status' => $extraction->status->value, 'version' => $extraction->version];
    }

    /**
     * The status of one extraction for `$viewer`. `$duplicateOf` is the earlier extraction of the same file only when
     * the viewer may see it (else null, so the answer never tells that someone else uploaded the same file).
     * `$splitGroupVisible` is false when the viewer may not see the first part of the split file, whose id the group
     * is (ZNT-I6): `split_group` is then null.
     *
     * @return array{id: string, document_type: string, status: string, version: int, confidence: float|null, engine: string|null, failure: string|null, issues: list<array{code: string, field: string, severity: string}>, subjects: list<array{type: string, id: string, label: string}>, duplicate_of: string|null, split_group: string|null, split_part: int|null, decided_automatically: bool, reopen_until: string|null, data_purged: bool, created_at: string, updated_at: string, reviewed_at: string|null}
     */
    public function detail(Extraction $extraction, ActorId $viewer, ?Extraction $duplicateOf = null, bool $splitGroupVisible = true): array
    {
        $subjects = [];
        foreach ($extraction->subjects as $subject) {
            $label = $this->subjects->label($viewer, $extraction->tenant, $subject);
            if ($label !== null) {
                $subjects[] = self::subject($subject, $label);
            }
        }

        return [
            'id'            => $extraction->id->value,
            'document_type' => $extraction->documentType,
            'status'        => $extraction->status->value,
            'version'       => $extraction->version,
            'confidence'    => $extraction->confidence === null ? null : round($extraction->confidence, 3),
            'engine'        => $extraction->engine,
            'failure'       => $extraction->failure,
            'issues'        => array_map(static fn (Issue $i): array => $i->toArray(), $extraction->issues),
            'subjects'      => $subjects,
            'duplicate_of'  => $duplicateOf?->id->value,
            'split_group'   => $splitGroupVisible ? $extraction->splitGroup?->value : null,
            'split_part'    => $extraction->splitPart,
            // An automatic approval (Q-DX2-7) and until when it may be reopened (Q-DX2-8).
            'decided_automatically' => $extraction->decidedAutomatically,
            'reopen_until'          => $extraction->reopenUntil instanceof DateTimeImmutable ? self::date($extraction->reopenUntil) : null,
            'data_purged'           => $extraction->isDataPurged(),
            'created_at'            => self::date($extraction->createdAt),
            'updated_at'            => self::date($extraction->updatedAt),
            'reviewed_at'           => $extraction->reviewedAt instanceof DateTimeImmutable ? self::date($extraction->reviewedAt) : null,
        ];
    }

    /**
     * The typed result of an extraction: the canonical payload of its document type with the field confidence.
     *
     * @return array{id: string, document_type: string, schema_version: int, status: string, version: int, data: array<string, mixed>|stdClass, field_confidence: array<string, float>|stdClass}
     */
    public function result(Extraction $extraction, DocumentTypeInterface $type): array
    {
        return [
            'id'               => $extraction->id->value,
            'document_type'    => $extraction->documentType,
            'schema_version'   => $type->schemaVersion(),
            'status'           => $extraction->status->value,
            'version'          => $extraction->version,
            'data'             => $extraction->payload === [] ? new stdClass() : $extraction->payload,
            'field_confidence' => $extraction->fieldConfidence === [] ? new stdClass() : $extraction->fieldConfidence,
        ];
    }

    /**
     * The three-way match proposals of an extraction (0.2.1), from its point of view: the other document's id and
     * type, the decision and the issue codes with line positions (0-based; `line` of this document, `related_line`
     * of the other). The caller passes only proposals whose other document the viewer may see. The reviewer's id is
     * never shown.
     *
     * @param list<array{match: ThreeWayMatch, related: Extraction}> $matches
     *
     * @return array{id: string, version: int, matches: list<array{related_id: string, related_type: string, decision: string, decided_at: string|null, issues: list<array{code: string, line: int|null, related_line: int|null}>}>}
     */
    public function matches(Extraction $extraction, array $matches): array
    {
        $out = [];
        foreach ($matches as ['match' => $match, 'related' => $related]) {
            $out[] = [
                'related_id'   => $related->id->value,
                'related_type' => $related->documentType,
                'decision'     => $match->decision->value,
                'decided_at'   => $match->decidedAt instanceof DateTimeImmutable ? self::date($match->decidedAt) : null,
                'issues'       => $match->issuesFor($extraction->id),
            ];
        }

        return ['id' => $extraction->id->value, 'version' => $extraction->version, 'matches' => $out];
    }

    /**
     * A linked record.
     *
     * @return array{type: string, id: string, label: string}
     */
    private static function subject(SubjectRef $subject, string $label): array
    {
        return ['type' => $subject->type, 'id' => $subject->id, 'label' => $label];
    }

    /**
     * RFC 3339 text of a date.
     */
    private static function date(DateTimeImmutable $date): string
    {
        return $date->format(DATE_ATOM);
    }
}
