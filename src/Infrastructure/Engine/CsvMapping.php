<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Engine;

use DateTimeImmutable;
use InvalidArgumentException;

use function array_keys;
use function array_diff;
use function in_array;
use function preg_match;
use function sprintf;
use function str_replace;
use function strlen;
use function trim;

/**
 * How one bank's CSV export of movements reads (`engines.csv.mappings.<name>`): the header line that identifies it,
 * the delimiter, the number and date formats and which column holds which field (0-based). The amount is either one
 * signed `amount` column or a `debit` and a `credit` column.
 */
final readonly class CsvMapping
{
    /** Fields a column may map to. */
    public const FIELDS = ['date', 'value_date', 'description', 'reference', 'amount', 'debit', 'credit', 'balance'];

    /**
     * @param array<string, int> $columns field => column index
     *
     * @throws InvalidArgumentException on an unusable mapping
     */
    public function __construct(
        public string $name,
        public string $header,
        public array $columns,
        public string $delimiter = ',',
        public string $decimal = '.',
        public string $thousands = '',
        public string $dateFormat = 'Y-m-d',
        public ?string $currency = null,
        public ?string $iban = null,
    ) {
        if (trim($header) === '' || strlen($delimiter) !== 1 || strlen($decimal) !== 1 || strlen($thousands) > 1 || $decimal === $thousands) {
            throw new InvalidArgumentException(sprintf('CSV mapping "%s": header, delimiter or number format invalid.', $name));
        }
        if (array_diff(array_keys($columns), self::FIELDS) !== [] || !isset($columns['date']) || !(isset($columns['amount']) || (isset($columns['debit'], $columns['credit'])))) {
            throw new InvalidArgumentException(sprintf('CSV mapping "%s": columns need date and amount (or debit and credit), and only %s.', $name, \implode(', ', self::FIELDS)));
        }
    }

    /**
     * Whether `$firstLine` is this mapping's header (white space around it and a byte-order mark ignored).
     */
    public function matches(string $firstLine): bool
    {
        return trim(str_replace("\xEF\xBB\xBF", '', $firstLine)) === trim($this->header);
    }

    /**
     * A canonical decimal string of a cell, or null.
     */
    public function amount(?string $cell): ?string
    {
        if ($cell === null) {
            return null;
        }
        $text = trim($cell);
        if ($this->thousands !== '') {
            $text = str_replace($this->thousands, '', $text);
        }
        $text = str_replace($this->decimal, '.', $text);

        return preg_match('/\A[+-]?\d{1,15}(?:\.\d{1,4})?\z/D', $text) === 1 ? \ltrim($text, '+') : null;
    }

    /**
     * `Y-m-d` of a cell in the mapping's date format, or null.
     */
    public function date(?string $cell): ?string
    {
        if ($cell === null || trim($cell) === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!' . $this->dateFormat, trim($cell));

        return $date === false || $date->format($this->dateFormat) !== trim($cell) ? null : $date->format('Y-m-d');
    }

    /**
     * Whether the mapping reads the field.
     */
    public function has(string $field): bool
    {
        return in_array($field, array_keys($this->columns), true);
    }
}
