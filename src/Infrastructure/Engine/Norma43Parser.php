<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;

use function array_shift;
use function count;
use function is_string;
use function ltrim;
use function mb_check_encoding;
use function mb_convert_encoding;
use function preg_match;
use function preg_split;
use function rtrim;
use function str_pad;
use function strlen;
use function substr;
use function trim;

use const STR_PAD_RIGHT;

/**
 * Reads AEB Norma 43 (Cuaderno 43) account statements: fixed-width 80-character records `11` (account header), `22`
 * (movement), `23` (extra concept), `33` (account totals) and `88` (end). Every account of the file is read (at most
 * {@see self::MAX_ACCOUNTS}): the first is the candidate, the others its siblings, in file order (the pipeline stores
 * one extraction per account, or keeps the first only, `engines.norma43.split_accounts`). The IBAN is built from the bank, branch and account numbers with the computed control digits. ISO-8859-1 files are
 * converted to UTF-8. Deterministic: confidence 1.
 */
final class Norma43Parser extends AbstractBankFileParser
{
    /** Engine name. */
    public const NAME = 'norma43';

    /** Most accounts read from one file: one more than the largest `engines.norma43.max_accounts`. */
    public const MAX_ACCOUNTS = 201;

    /** ISO 4217 numeric → alpha codes of the currencies banks use in Norma 43. */
    private const CURRENCIES = ['978' => 'EUR', '840' => 'USD', '826' => 'GBP', '756' => 'CHF'];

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
    protected function recognises(string $bytes): bool
    {
        return preg_match('/\A(?:\xEF\xBB\xBF)?11\d{18}\d{12}[12]\d{14}\d{3}/', $bytes) === 1;
    }

    /**
     * {@inheritDoc}
     */
    public function extract(ExtractionInput $input, DocumentTypeInterface $type): EngineCandidate
    {
        $text  = mb_check_encoding($input->bytes(), 'UTF-8') ? $input->bytes() : mb_convert_encoding($input->bytes(), 'UTF-8', 'ISO-8859-1');
        $lines = preg_split('/\r\n|\r|\n/', ltrim($text, "\xEF\xBB\xBF")) ?: [];

        $accounts  = [];
        $statement = null;
        $movements = [];
        $closing   = null;
        foreach ($lines as $line) {
            $line = str_pad(rtrim($line, "\r\n"), 80, ' ', STR_PAD_RIGHT);
            $code = substr($line, 0, 2);
            if ($code === '11') {
                if ($statement !== null) {
                    $accounts[] = [...$statement, 'closing_balance' => $closing, 'movements' => $movements];
                }
                $statement = null;
                if (count($accounts) >= self::MAX_ACCOUNTS) {
                    // Enough to exceed any configured cap: the pipeline refuses the file, the rest is not read.
                    break;
                }
                $statement = $this->header($line);
                $movements = [];
                $closing   = null;
            } elseif ($statement === null) {
                continue;
            } elseif ($code === '22') {
                $movements[] = $this->movement($line);
            } elseif ($code === '23' && $movements !== []) {
                $last                            = count($movements) - 1;
                $extra                           = trim(trim(substr($line, 4, 38)) . ' ' . trim(substr($line, 42, 38)));
                $previous                        = $movements[$last]['description'] ?? '';
                $movements[$last]['description'] = trim((is_string($previous) ? $previous : '') . ' ' . $extra);
            } elseif ($code === '33') {
                $closing = $this->signed(substr($line, 58, 1), substr($line, 59, 14));
            }
        }
        if ($statement !== null) {
            $accounts[] = [...$statement, 'closing_balance' => $closing, 'movements' => $movements];
        }
        if ($accounts === []) {
            throw new EngineDeclinedException();
        }
        $first = array_shift($accounts);

        return new EngineCandidate($first, [], 1.0, null, new EngineUsage(1), siblings: $accounts);
    }

    /**
     * Fields of a `11` record.
     *
     * @return array<string, mixed>
     */
    private function header(string $line): array
    {
        $bank    = substr($line, 2, 4);
        $branch  = substr($line, 6, 4);
        $account = substr($line, 10, 10);

        return [
            'account'         => ['name' => trim(substr($line, 51, 26)) ?: null, 'iban' => self::iban($bank, $branch, $account)],
            'currency'        => self::CURRENCIES[substr($line, 47, 3)] ?? null,
            'period_start'    => self::date(substr($line, 20, 6)),
            'period_end'      => self::date(substr($line, 26, 6)),
            'opening_balance' => $this->signed(substr($line, 32, 1), substr($line, 33, 14)),
        ];
    }

    /**
     * Fields of a `22` record.
     *
     * @return array<string, mixed>
     */
    private function movement(string $line): array
    {
        $reference = trim(substr($line, 52, 12) . ' ' . substr($line, 64, 16));

        return [
            'date'        => self::date(substr($line, 10, 6)),
            'value_date'  => self::date(substr($line, 16, 6)),
            'amount'      => $this->signed(substr($line, 27, 1), substr($line, 28, 14)),
            'description' => null,
            'reference'   => $reference === '' ? null : $reference,
        ];
    }

    /**
     * A signed decimal string: key 1 = debit (negative), 2 = credit; 14 digits with 2 decimals.
     */
    private function signed(string $key, string $digits): ?string
    {
        if (preg_match('/\A\d{14}\z/D', $digits) !== 1 || ($key !== '1' && $key !== '2')) {
            return null;
        }
        $value = ltrim(substr($digits, 0, 12), '0');
        $value = ($value === '' ? '0' : $value) . '.' . substr($digits, 12, 2);

        return $key === '1' && $value !== '0.00' ? '-' . $value : $value;
    }

    /**
     * `YYMMDD` → `20YY-MM-DD`.
     */
    private static function date(string $yymmdd): ?string
    {
        return preg_match('/\A(\d{2})(\d{2})(\d{2})\z/D', $yymmdd, $m) === 1 ? '20' . $m[1] . '-' . $m[2] . '-' . $m[3] : null;
    }

    /**
     * The Spanish IBAN of a bank / branch / account number (CCC control digits computed), or null.
     */
    public static function iban(string $bank, string $branch, string $account): ?string
    {
        if (preg_match('/\A\d{4}\z/D', $bank) !== 1 || preg_match('/\A\d{4}\z/D', $branch) !== 1 || preg_match('/\A\d{10}\z/D', $account) !== 1) {
            return null;
        }
        $ccc = $bank . $branch . self::control('00' . $bank . $branch) . self::control($account) . $account;
        // ES + 00, moved to the end: E = 14, S = 28.
        $number    = $ccc . '142800';
        $remainder = 0;
        for ($i = 0, $n = strlen($number); $i < $n; ++$i) {
            $remainder = ($remainder * 10 + (int) $number[$i]) % 97;
        }
        $check = 98 - $remainder;

        return 'ES' . ($check < 10 ? '0' : '') . $check . $ccc;
    }

    /**
     * One CCC control digit of 10 digits.
     */
    private static function control(string $digits): string
    {
        $weights = [1, 2, 4, 8, 5, 10, 9, 7, 3, 6];
        $sum     = 0;
        foreach ($weights as $i => $weight) {
            $sum += (int) $digits[$i] * $weight;
        }
        $digit = 11 - $sum % 11;

        return (string) ($digit === 11 ? 0 : ($digit === 10 ? 1 : $digit));
    }
}
