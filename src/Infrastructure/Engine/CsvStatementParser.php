<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Document\BankStatement;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;

use function array_slice;
use function count;
use function mb_check_encoding;
use function mb_convert_encoding;
use function preg_split;
use function str_getcsv;
use function trim;

/**
 * Reads bank CSV exports of movements through the configured mappings (the first line picks the mapping). Opening
 * and closing balances come from the balance column when the mapping has one (opening = first balance − first
 * amount); otherwise they stay empty for the reviewer. Deterministic: confidence 1.
 */
final class CsvStatementParser extends AbstractBankFileParser
{
    /** Engine name. */
    public const NAME = 'csv_mapping';

    /** @var list<CsvMapping> */
    private readonly array $mappings;

    /**
     * @param iterable<CsvMapping> $mappings
     */
    public function __construct(iterable $mappings = [])
    {
        $list = [];
        foreach ($mappings as $mapping) {
            $list[] = $mapping;
        }
        $this->mappings = $list;
    }

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * {@inheritDoc}
     */
    public function isAvailable(TenantId $tenant): bool
    {
        return $this->mappings !== [];
    }

    /**
     * {@inheritDoc}
     */
    protected function recognises(string $bytes): bool
    {
        return $this->mapping($this->lines($bytes)[0] ?? '') instanceof CsvMapping;
    }

    /**
     * {@inheritDoc}
     */
    public function extract(ExtractionInput $input, DocumentTypeInterface $type): EngineCandidate
    {
        $lines   = $this->lines($input->bytes());
        $mapping = $this->mapping($lines[0] ?? '') ?? throw new EngineDeclinedException();

        $movements = [];
        foreach (array_slice($lines, 1, BankStatement::MAX_MOVEMENTS) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells  = str_getcsv($line, $mapping->delimiter, '"', '');
            $cell   = static fn (string $field): ?string => $mapping->has($field) ? ($cells[$mapping->columns[$field]] ?? null) : null;
            $amount = $mapping->amount($cell('amount'));
            if (!$mapping->has('amount')) {
                $debit  = $mapping->amount($cell('debit'));
                $credit = $mapping->amount($cell('credit'));
                if ($credit !== null && Decimal::of($credit)->units !== 0) {
                    $amount = $credit;
                } elseif ($debit !== null) {
                    // Debits may be written positive or negative: a movement out is always negative.
                    $amount = Decimal::of($debit)->units > 0 ? Decimal::of($debit)->negate()->toString() : $debit;
                }
            }
            $movements[] = [
                'date'        => $mapping->date($cell('date')),
                'value_date'  => $mapping->date($cell('value_date')),
                'amount'      => $amount,
                'description' => $cell('description'),
                'reference'   => $cell('reference'),
                'balance'     => $mapping->amount($cell('balance')),
            ];
        }

        $opening = null;
        $closing = null;
        if ($mapping->has('balance') && $movements !== []) {
            $first   = $movements[0];
            $last    = $movements[count($movements) - 1];
            $opening = $first['balance'] !== null && $first['amount'] !== null ? Decimal::of($first['balance'])->minus(Decimal::of($first['amount']))->format(2) : null;
            $closing = $last['balance'];
        }

        return new EngineCandidate([
            'account'         => ['iban' => $mapping->iban],
            'currency'        => $mapping->currency,
            'period_start'    => $movements[0]['date'] ?? null,
            'period_end'      => $movements[count($movements) - 1]['date'] ?? null,
            'opening_balance' => $opening,
            'closing_balance' => $closing,
            'movements'       => $movements,
        ], [], 1.0, null, new EngineUsage(1));
    }

    /**
     * The mapping whose header is `$line`, or null.
     */
    private function mapping(string $line): ?CsvMapping
    {
        foreach ($this->mappings as $mapping) {
            if ($mapping->matches($line)) {
                return $mapping;
            }
        }

        return null;
    }

    /**
     * Lines of the file in UTF-8 (ISO-8859-1 converted).
     *
     * @return list<string>
     */
    private function lines(string $bytes): array
    {
        $text = mb_check_encoding($bytes, 'UTF-8') ? $bytes : mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');

        return preg_split('/\r\n|\r|\n/', $text) ?: [];
    }
}
