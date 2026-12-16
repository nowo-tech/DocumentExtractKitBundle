<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;

use function html_entity_decode;
use function preg_match;
use function preg_match_all;
use function str_contains;
use function strtoupper;
use function substr;
use function trim;

use const ENT_QUOTES;
use const ENT_XML1;

/**
 * Reads OFX bank statements, SGML (1.x) and XML (2.x): account id, currency, period, ledger (closing) balance and the
 * transactions. OFX has no opening balance: it is derived as closing − movements, with confidence 0.9. Tags are read
 * with bounded patterns, never by an XML parser that could fetch anything.
 */
final class OfxParser extends AbstractBankFileParser
{
    /** Engine name. */
    public const NAME = 'ofx';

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
        $head = strtoupper(substr($bytes, 0, 1024));

        return str_contains($head, 'OFXHEADER') || str_contains($head, '<OFX>');
    }

    /**
     * {@inheritDoc}
     */
    public function extract(ExtractionInput $input, DocumentTypeInterface $type): EngineCandidate
    {
        $ofx = $input->bytes();
        if (preg_match('/<STMTRS>(.*?)(?:<\/STMTRS>|\z)/is', $ofx, $m) !== 1) {
            throw new EngineDeclinedException();
        }
        $statement = $m[1];
        $movements = [];
        $sum       = Decimal::zero();
        $complete  = true;
        preg_match_all('/<STMTTRN>(.*?)(?=<\/STMTTRN>|<STMTTRN>|<\/BANKTRANLIST>)/is', $statement, $transactions);
        foreach ($transactions[1] as $transaction) {
            $amount      = self::tag($transaction, 'TRNAMT');
            $name        = self::tag($transaction, 'NAME');
            $memo        = self::tag($transaction, 'MEMO');
            $movements[] = [
                'date'        => self::date(self::tag($transaction, 'DTPOSTED')),
                'value_date'  => self::date(self::tag($transaction, 'DTUSER')),
                'amount'      => $amount,
                'description' => trim(($name ?? '') . ' ' . ($memo ?? '')) ?: null,
                'reference'   => self::tag($transaction, 'FITID'),
            ];
            if ($amount !== null && Decimal::isCanonical($amount)) {
                $sum = $sum->plus(Decimal::of($amount));
            } else {
                $complete = false;
            }
        }
        $ledger  = preg_match('/<LEDGERBAL>(.*?)(?:<\/LEDGERBAL>|<AVAILBAL>|\z)/is', $statement, $lb) === 1 ? self::tag($lb[1], 'BALAMT') : null;
        $closing = $ledger !== null && Decimal::isCanonical($ledger) ? Decimal::of($ledger) : null;
        $opening = $closing instanceof Decimal && $complete ? $closing->minus($sum)->format(2) : null;

        $fields = [
            'account'         => ['iban' => self::tag($statement, 'ACCTID')],
            'bank'            => self::tag($statement, 'BANKID'),
            'currency'        => self::tag($statement, 'CURDEF'),
            'period_start'    => self::date(self::tag($statement, 'DTSTART')),
            'period_end'      => self::date(self::tag($statement, 'DTEND')),
            'opening_balance' => $opening,
            'closing_balance' => $closing?->format(2),
            'movements'       => $movements,
        ];

        return new EngineCandidate($fields, ['opening_balance' => 0.9], 1.0, null, new EngineUsage(1));
    }

    /**
     * The value of the first `<TAG>value` (SGML, no closing tag) or `<TAG>value</TAG>` (XML), entity-decoded.
     */
    private static function tag(string $block, string $tag): ?string
    {
        if (preg_match('/<' . $tag . '>([^<\r\n]{1,512})/i', $block, $m) !== 1) {
            return null;
        }
        $value = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8'));

        return $value === '' ? null : $value;
    }

    /**
     * `YYYYMMDD[HHMMSS[.XXX]][[TZ]]` → `YYYY-MM-DD`.
     */
    private static function date(?string $value): ?string
    {
        return $value !== null && preg_match('/\A(\d{4})(\d{2})(\d{2})/', $value, $m) === 1 ? $m[1] . '-' . $m[2] . '-' . $m[3] : null;
    }
}
