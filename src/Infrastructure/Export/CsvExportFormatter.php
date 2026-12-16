<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Export;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExportFormatterInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;

use function array_map;
use function fwrite;
use function implode;
use function in_array;
use function preg_match;
use function str_contains;
use function str_replace;

use const DATE_ATOM;

/**
 * CSV export, one table per call (`header`: one row per document; `lines`, `taxes`, `movements`: one row per item),
 * RFC 4180: CRLF line ends, fields quoted when they hold the delimiter, a quote or a line break, quotes doubled.
 * Every row starts with `document_id`, `subject_type`, `subject_id`, `approved_at`. Delimiter and decimal separator
 * are configurable (default `,` and `.`; with `;` the decimal may be `,`). Formula injection: a text cell starting
 * with `=`, `+`, `-`, `@`, a tab or a carriage return gets a leading `'` — except plain numbers, which stay numbers.
 */
final readonly class CsvExportFormatter implements ExportFormatterInterface
{
    /**
     * @throws InvalidArgumentException when the delimiter and the decimal separator would clash
     */
    public function __construct(private string $delimiter = ',', private string $decimal = '.', private bool $bom = false)
    {
        if (!in_array($delimiter, [',', ';', "\t", '|'], true) || !in_array($decimal, ['.', ','], true) || $delimiter === $decimal) {
            throw new InvalidArgumentException('Invalid CSV delimiter or decimal separator.');
        }
    }

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'csv';
    }

    /**
     * {@inheritDoc}
     */
    public function mediaType(): string
    {
        return 'text/csv; charset=utf-8';
    }

    /**
     * {@inheritDoc}
     */
    public function extension(): string
    {
        return 'csv';
    }

    /**
     * {@inheritDoc}
     */
    public function write(iterable $extractions, DocumentTypeInterface $type, $out, string $table = 'header'): void
    {
        $columns = $type->csvTables()[$table] ?? [];
        $meta    = ['document_id', 'subject_type', 'subject_id', 'approved_at'];
        if ($this->bom) {
            fwrite($out, "\xEF\xBB\xBF");
        }
        $this->line($out, [...$meta, ...$columns]);
        foreach ($extractions as $extraction) {
            $prefix = [$extraction->id->value, $extraction->subject?->type, $extraction->subject?->id, $extraction->reviewedAt?->format(DATE_ATOM)];
            foreach ($type->csvRows($table, $extraction->payload) as $row) {
                $this->line($out, [...$prefix, ...array_map(static fn (string $column): ?string => $row[$column] ?? null, $columns)]);
            }
        }
    }

    /**
     * Writes one record.
     *
     * @param resource $out
     * @param list<string|null> $cells
     */
    private function line($out, array $cells): void
    {
        fwrite($out, implode($this->delimiter, array_map($this->cell(...), $cells)) . "\r\n");
    }

    /**
     * One escaped cell.
     */
    public function cell(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (preg_match('/\A-?\d+(?:\.\d+)?\z/D', $value) === 1) {
            return $this->decimal === '.' ? $value : str_replace('.', $this->decimal, $value);
        }
        if (in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $value = "'" . $value;
        }
        if (str_contains($value, $this->delimiter) || str_contains($value, '"') || str_contains($value, "\n") || str_contains($value, "\r")) {
            return '"' . str_replace('"', '""', $value) . '"';
        }

        return $value;
    }
}
