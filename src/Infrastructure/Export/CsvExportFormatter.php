<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Export;

use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExportFormatterInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExportOptions;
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
 * Every row starts with `document_id`, `subjects` (`type:id` separated by spaces) and `approved_at`. Delimiter and
 * decimal separator are the tenant's (default `,` and `.`; with `;` the decimal may be `,`). Formula injection: a text cell starting
 * with `=`, `+`, `-`, `@`, a tab or a carriage return gets a leading `'` — except plain numbers, which stay numbers.
 */
final readonly class CsvExportFormatter implements ExportFormatterInterface
{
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
    public function write(iterable $extractions, DocumentTypeInterface $type, $out, string $table = 'header', ExportOptions $options = new ExportOptions()): int
    {
        $columns = $type->csvTables()[$table] ?? [];
        $meta    = ['document_id', 'subjects', 'approved_at'];
        if ($options->bom) {
            fwrite($out, "\xEF\xBB\xBF");
        }
        $this->line($out, [...$meta, ...$columns], $options);
        $count = 0;
        foreach ($extractions as $extraction) {
            $subjects = $extraction->subjects === [] ? null : implode(' ', array_map(static fn (SubjectRef $s): string => $s->type . ':' . $s->id, $extraction->subjects));
            $prefix   = [$extraction->id->value, $subjects, $extraction->reviewedAt?->format(DATE_ATOM)];
            foreach ($type->csvRows($table, $extraction->payload) as $row) {
                $this->line($out, [...$prefix, ...array_map(static fn (string $column): ?string => $row[$column] ?? null, $columns)], $options);
            }
            ++$count;
        }

        return $count;
    }

    /**
     * Writes one record.
     *
     * @param resource $out
     * @param list<string|null> $cells
     */
    private function line($out, array $cells, ExportOptions $options): void
    {
        fwrite($out, implode($options->delimiter, array_map(static fn (?string $cell): string => self::cell($cell, $options), $cells)) . "\r\n");
    }

    /**
     * One escaped cell.
     */
    public static function cell(?string $value, ExportOptions $options = new ExportOptions()): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (preg_match('/\A-?\d+(?:\.\d+)?\z/D', $value) === 1) {
            return $options->decimal === '.' ? $value : str_replace('.', $options->decimal, $value);
        }
        if (in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $value = "'" . $value;
        }
        if (str_contains($value, $options->delimiter) || str_contains($value, '"') || str_contains($value, "\n") || str_contains($value, "\r")) {
            return '"' . str_replace('"', '""', $value) . '"';
        }

        return $value;
    }
}
