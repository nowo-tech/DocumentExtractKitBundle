<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Type;

use Nowo\DocumentExtractKitBundle\Application\AutoApproval;
use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;
use Nowo\DocumentExtractKitBundle\Domain\Validation\IbanValidator;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Domain\Validation\TaxIdValidator;

use function array_map;
use function count;
use function end;
use function in_array;
use function is_array;
use function is_bool;
use function is_scalar;
use function is_string;
use function max;
use function min;
use function preg_match;
use function preg_match_all;
use function strtoupper;

/**
 * Shared helpers of the built-in document types: confidence bookkeeping, party checks, sum tolerances and the text
 * patterns of the heuristic field finder. A host type may extend it or implement the interface directly.
 */
abstract class AbstractDocumentType implements DocumentTypeInterface
{
    /** Confidence a field reaches when a deterministic check confirms it. */
    protected const CONFIRMED = 0.97;

    /** Rounding tolerance of one amount. */
    protected const CENT = '0.01';

    /**
     * The row lists a reviewer may add rows to and remove rows from (`lines`, `taxes`, `movements`…), each with the
     * most rows it may hold. The fields of a row are the `<collection>.*.<field>` paths of {@see editableFields()}.
     * Empty by default: a host type opts in (additive, 0.2).
     *
     * @return array<string, int>
     */
    public function editableCollections(): array
    {
        return [];
    }

    /**
     * The material fields of the type for the auto-approval (0.2.1, owner decision B on the confidence gate): dotted
     * paths of scalar values (`total`, `issuer.tax_id`) or of every row of a list (`movements.*.amount`). In the read
     * confidence of {@see AutoApproval} an empty material field counts as 0,
     * so a sparse reading no longer scores higher than a complete one. Empty by default: a host type opts in (additive);
     * its empty fields are then left out of the read confidence as in 0.2.0.
     *
     * @return list<string>
     */
    public function autoApprovalFields(): array
    {
        return [];
    }

    /**
     * The engine confidence of every scalar leaf of the payload (missing values 0).
     *
     * @param array<array-key, mixed> $payload
     * @param array<string, float> $engine
     *
     * @return array<string, float>
     */
    protected function baseConfidence(array $payload, array $engine, float $default, string $prefix = ''): array
    {
        $out = [];
        foreach ($payload as $key => $value) {
            $path = $prefix . $key;
            if (is_array($value)) {
                $out += $this->baseConfidence($value, $engine, $default, $path . '.');
                continue;
            }
            if ($value === null) {
                $out[$path] = 0.0;
                continue;
            }
            $out[$path] = max(0.0, min(1.0, $engine[$path] ?? $default));
        }

        return $out;
    }

    /**
     * Raises the confidence of the listed fields (when present) to {@see self::CONFIRMED}.
     *
     * @param array<string, float> $confidence
     * @param list<string> $fields
     */
    protected function confirm(array &$confidence, array $fields): void
    {
        foreach ($fields as $field) {
            if (isset($confidence[$field]) && $confidence[$field] > 0.0) {
                $confidence[$field] = max($confidence[$field], self::CONFIRMED);
            }
        }
    }

    /**
     * Tolerance of a sum of `$terms` rounded amounts (one cent each, at least one, at most five).
     */
    protected function tolerance(int $terms): Decimal
    {
        return Decimal::of(self::CENT)->times(Decimal::of((string) max(1, min(5, $terms))));
    }

    /**
     * A decimal of the payload, or null.
     *
     * @param array<array-key, mixed> $data
     */
    protected function decimal(array $data, string $key): ?Decimal
    {
        $value = $data[$key] ?? null;

        return is_string($value) && Decimal::isCanonical($value) ? Decimal::of($value) : null;
    }

    /**
     * Checks the tax id and IBAN of a party; confirms the fields that pass.
     *
     * @param array<string, float> $confidence
     *
     * @return list<Issue>
     */
    protected function checkParty(Party $party, string $role, array &$confidence): array
    {
        $issues = [];
        if ($party->taxId !== null) {
            $verdict = TaxIdValidator::check($party->taxId);
            if ($verdict === TaxIdValidator::VALID) {
                $this->confirm($confidence, [$role . '.tax_id']);
            } elseif ($verdict === TaxIdValidator::INVALID) {
                $issues[] = Issue::error('TAX_ID_INVALID', $role . '.tax_id');
            } else {
                $issues[] = Issue::warning('TAX_ID_UNVERIFIED', $role . '.tax_id');
            }
        }
        if ($party->iban !== null) {
            if (IbanValidator::isValid($party->iban)) {
                $this->confirm($confidence, [$role . '.iban']);
            } else {
                $issues[] = Issue::error('IBAN_INVALID', $role . '.iban');
            }
        }

        return $issues;
    }

    /**
     * Scalar CSV value of a payload value.
     */
    protected function cell(mixed $value): ?string
    {
        if ($value === null || !is_scalar($value)) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return (string) $value;
    }

    /**
     * Flattens a party into `<role>_name`, `<role>_tax_id`, `<role>_iban`, `<role>_email`, `<role>_country` cells.
     *
     * @param array<array-key, mixed> $payload
     *
     * @return array<string, string|null>
     */
    protected function partyCells(array $payload, string $role): array
    {
        $party = is_array($payload[$role] ?? null) ? $payload[$role] : [];

        return [
            $role . '_name'    => $this->cell($party['name'] ?? null),
            $role . '_tax_id'  => $this->cell($party['tax_id'] ?? null),
            $role . '_iban'    => $this->cell($party['iban'] ?? null),
            $role . '_email'   => $this->cell($party['email'] ?? null),
            $role . '_country' => $this->cell($party['country'] ?? null),
        ];
    }

    /**
     * Spanish and EU tax ids found in a text, in order of appearance (normalised).
     *
     * @return list<string>
     */
    protected function findTaxIds(string $text): array
    {
        preg_match_all('/\b(?:ES)?(?:[0-9XYZKLM]\d{7}[A-Z]|[ABCDEFGHJNPQRSUVW][\s.-]?\d{7}[0-9A-J]|\d{8}[\s-]?[A-Z])\b/u', strtoupper($text), $m);
        $ids = [];
        foreach ($m[0] as $raw) {
            $id = Coerce::identifier($raw, 20);
            if ($id !== null && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * The first IBAN found in a text (normalised, check digits valid), or null.
     */
    protected function findIban(string $text): ?string
    {
        preg_match_all('/\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]{4}){3,7}(?:[ ]?[A-Z0-9]{1,4})?\b/', strtoupper($text), $m);
        foreach ($m[0] as $raw) {
            $iban = Coerce::identifier($raw, 34);
            if ($iban !== null && IbanValidator::isValid($iban)) {
                return $iban;
            }
        }

        return null;
    }

    /**
     * The amount following the last match of a label (`total`, `base imponible`…) on the same line, or null.
     */
    protected function findAmountAfter(string $text, string $labelPattern): ?string
    {
        if (preg_match_all('/(?:' . $labelPattern . ')[^\n\d-]{0,40}(-?\d[\d.,]*\d|\d)/iu', $text, $m) < 1) {
            return null;
        }
        $last = end($m[1]);

        return $last === false ? null : Coerce::decimal($last)?->format(2);
    }

    /**
     * The first date found in a text, or the one following `$labelPattern` when given and found.
     */
    protected function findDate(string $text, ?string $labelPattern = null): ?string
    {
        $date = '(\d{1,2}[\/.-]\d{1,2}[\/.-]\d{2,4}|\d{4}-\d{2}-\d{2})';
        if ($labelPattern !== null && preg_match('/(?:' . $labelPattern . ')[^\n\d]{0,30}' . $date . '/iu', $text, $m) === 1) {
            return Coerce::date($m[1]);
        }
        if (preg_match('/' . $date . '/u', $text, $m) === 1) {
            return Coerce::date($m[1]);
        }

        return null;
    }

    /**
     * `EUR` when the text shows a euro sign or code, `USD` / `GBP` likewise, else null.
     */
    protected function findCurrency(string $text): ?string
    {
        foreach (['EUR' => '/€|\bEUR\b/u', 'USD' => '/\$|\bUSD\b/u', 'GBP' => '/£|\bGBP\b/u'] as $code => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return $code;
            }
        }

        return null;
    }

    /**
     * Rows of a list in the payload, each prefixed with `document_line` (1-based).
     *
     * @param array<array-key, mixed> $payload
     * @param list<string> $columns
     *
     * @return list<array<string, string|null>>
     */
    protected function listRows(array $payload, string $key, array $columns): array
    {
        $items = is_array($payload[$key] ?? null) ? $payload[$key] : [];
        $rows  = [];
        $n     = 0;
        foreach ($items as $item) {
            $item = is_array($item) ? $item : [];
            $row  = ['position' => (string) ++$n];
            foreach ($columns as $column) {
                $row[$column] = $this->cell($item[$column] ?? null);
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Sum of the decimals of `$key` in each item of a list; null when any is missing or the list is empty.
     *
     * @param array<array-key, mixed> $items
     */
    protected function sum(array $items, string $key): ?Decimal
    {
        if ($items === []) {
            return null;
        }
        $sum = Decimal::zero();
        foreach ($items as $item) {
            $value = is_array($item) ? $this->decimal($item, $key) : null;
            if (!$value instanceof Decimal) {
                return null;
            }
            $sum = $sum->plus($value);
        }

        return $sum;
    }

    /**
     * Number of items of a list in the payload.
     *
     * @param array<array-key, mixed> $payload
     */
    protected function countOf(array $payload, string $key): int
    {
        return is_array($payload[$key] ?? null) ? count($payload[$key]) : 0;
    }

    /**
     * The list of a payload key (or empty).
     *
     * @param array<array-key, mixed> $payload
     *
     * @return list<array<array-key, mixed>>
     */
    protected function items(array $payload, string $key): array
    {
        $items = is_array($payload[$key] ?? null) ? $payload[$key] : [];

        return array_map(static fn (mixed $i): array => is_array($i) ? $i : [], array_values($items));
    }
}
