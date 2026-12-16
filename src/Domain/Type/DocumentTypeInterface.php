<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Validation\ValidationReport;

/**
 * A kind of document the bundle can extract (`receipt`, `invoice`, `bank_statement`, or a host's own type tagged
 * `nowo_document_extract_kit.document_type`). It owns everything type-specific: the JSON schema engines fill, the
 * instructions for a model, the heuristic field finder for OCR text, normalisation, deterministic validation and the
 * CSV tables. Implementations hold no state (FrankenPHP worker mode).
 */
interface DocumentTypeInterface
{
    /**
     * The type name, `[a-z][a-z0-9_]{0,31}`; stored with every extraction.
     */
    public function name(): string;

    /**
     * Version of the canonical payload shape; bumped on any breaking change and carried by exports.
     */
    public function schemaVersion(): int;

    /**
     * JSON schema (draft 2020-12 subset accepted by structured outputs: no numeric or length bounds, every object
     * closed with `additionalProperties: false`, every property required, optional values as `["…", "null"]`).
     *
     * @return array<string, mixed>
     */
    public function jsonSchema(): array;

    /**
     * Task instructions for a model engine (English). The document itself is passed separately and is untrusted.
     */
    public function instructions(): string;

    /**
     * Raw fields found by heuristics in OCR or text-layer text (labels, patterns); unknown values are left out.
     *
     * @return array<string, mixed>
     */
    public function findFields(string $text): array;

    /**
     * The canonical payload of untrusted raw fields: every value coerced or dropped, nothing else kept.
     *
     * @param array<array-key, mixed> $fields
     *
     * @return array<string, mixed>
     */
    public function normalise(array $fields): array;

    /**
     * Deterministic checks of a canonical payload (sums, tax, ids, dates, balances) and the confidence of each field,
     * starting from the engine's figures.
     *
     * @param array<string, mixed> $payload
     * @param array<string, float> $engineConfidence
     */
    public function validate(array $payload, array $engineConfidence, float $defaultConfidence): ValidationReport;

    /**
     * The parties of a canonical payload by role (`issuer`, `recipient`, `merchant`, `account`), for party resolution.
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, Party>
     */
    public function parties(array $payload): array;

    /**
     * Column names of each CSV table (`header` is required; `lines`, `movements`… optional).
     *
     * @return array<string, list<string>>
     */
    public function csvTables(): array;

    /**
     * The rows of one CSV table for a canonical payload, each keyed by the table's columns (values unescaped).
     *
     * @param array<string, mixed> $payload
     *
     * @return list<array<string, string|null>>
     */
    public function csvRows(string $table, array $payload): array;

    /**
     * Fields a reviewer may edit, as dotted paths of scalar values (`number`, `issuer.tax_id`, `total`). Lines and
     * movements are edited by index (`lines.*.amount`).
     *
     * @return list<string>
     */
    public function editableFields(): array;

    /**
     * The typed document of a canonical payload (consumers of approved data read it through the reader port).
     *
     * @param array<string, mixed> $payload
     */
    public function hydrate(array $payload): object;
}
