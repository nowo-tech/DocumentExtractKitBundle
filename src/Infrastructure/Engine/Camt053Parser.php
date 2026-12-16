<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Engine;

use DOMDocument;
use DOMDocumentType;
use DOMElement;
use DOMNode;
use DOMXPath;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;

use function in_array;
use function libxml_clear_errors;
use function libxml_use_internal_errors;
use function preg_match;
use function str_contains;
use function substr;
use function trim;

use const LIBXML_NONET;

/**
 * Reads ISO 20022 CAMT.053 bank-to-customer statements (any `camt.053.001.xx` version): the first statement's account
 * IBAN, owner, servicer, currency, period, opening (`OPBD` / `PRCD`) and closing (`CLBD`) balances and entries. The
 * XML is parsed without network access, entity expansion or a document type (a DOCTYPE is refused). Deterministic.
 */
final class Camt053Parser extends AbstractBankFileParser
{
    /** Engine name. */
    public const NAME = 'camt053';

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
        $head = substr($bytes, 0, 2048);

        return str_contains($head, 'camt.053') && str_contains($head, '<');
    }

    /**
     * {@inheritDoc}
     */
    public function extract(ExtractionInput $input, DocumentTypeInterface $type): EngineCandidate
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $input->bytes()) === 1) {
            throw new EngineDeclinedException();
        }
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded   = $document->loadXML($input->bytes(), LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        // The byte check above is encoding-blind (a UTF-16 file hides its declaration): refuse any document type after
        // parsing too. Entities are never substituted (no LIBXML_NOENT / DTDLOAD) and the network is off.
        if (!$loaded || $document->doctype instanceof DOMDocumentType) {
            throw new EngineDeclinedException();
        }
        $xpath     = new DOMXPath($document);
        $statement = self::nodes($xpath, '//*[local-name()="Stmt"]', null)[0] ?? null;
        if (!$statement instanceof DOMElement) {
            throw new EngineDeclinedException();
        }

        $fields = [
            'account' => [
                'name' => $this->text($xpath, './*[local-name()="Acct"]/*[local-name()="Ownr"]/*[local-name()="Nm"]', $statement),
                'iban' => $this->text($xpath, './*[local-name()="Acct"]/*[local-name()="Id"]/*[local-name()="IBAN"]', $statement),
            ],
            'bank'            => $this->text($xpath, './*[local-name()="Acct"]/*[local-name()="Svcr"]//*[local-name()="Nm" or local-name()="BIC" or local-name()="BICFI"]', $statement),
            'currency'        => $this->text($xpath, './*[local-name()="Acct"]/*[local-name()="Ccy"]', $statement),
            'period_start'    => $this->text($xpath, './*[local-name()="FrToDt"]/*[local-name()="FrDtTm"]', $statement),
            'period_end'      => $this->text($xpath, './*[local-name()="FrToDt"]/*[local-name()="ToDtTm"]', $statement),
            'opening_balance' => $this->balance($xpath, $statement, ['OPBD', 'PRCD']),
            'closing_balance' => $this->balance($xpath, $statement, ['CLBD']),
            'movements'       => [],
        ];
        foreach (self::nodes($xpath, './*[local-name()="Ntry"]', $statement) as $entry) {
            $fields['movements'][] = [
                'date'        => $this->text($xpath, './*[local-name()="BookgDt"]/*', $entry),
                'value_date'  => $this->text($xpath, './*[local-name()="ValDt"]/*', $entry),
                'amount'      => $this->amount($xpath, $entry),
                'description' => $this->text($xpath, './/*[local-name()="RmtInf"]/*[local-name()="Ustrd"]', $entry) ?? $this->text($xpath, './*[local-name()="AddtlNtryInf"]', $entry),
                'reference'   => $this->text($xpath, './*[local-name()="AcctSvcrRef"]', $entry),
            ];
        }

        return new EngineCandidate($fields, [], 1.0, null, new EngineUsage(1));
    }

    /**
     * The trimmed text of the first match, or null.
     */
    private function text(DOMXPath $xpath, string $query, DOMNode $context): ?string
    {
        $node = self::nodes($xpath, $query, $context)[0] ?? null;
        $text = $node === null ? '' : trim($node->textContent);

        return $text === '' ? null : $text;
    }

    /**
     * The signed amount of a balance of one of the codes.
     *
     * @param list<string> $codes
     */
    private function balance(DOMXPath $xpath, DOMElement $statement, array $codes): ?string
    {
        foreach (self::nodes($xpath, './*[local-name()="Bal"]', $statement) as $balance) {
            $code = $this->text($xpath, './*[local-name()="Tp"]/*[local-name()="CdOrPrtry"]/*[local-name()="Cd"]', $balance);
            if ($code !== null && in_array($code, $codes, true)) {
                return $this->amount($xpath, $balance);
            }
        }

        return null;
    }

    /**
     * `Amt` signed by `CdtDbtInd` (`DBIT` = negative).
     */
    private function amount(DOMXPath $xpath, DOMNode $node): ?string
    {
        $amount = $this->text($xpath, './*[local-name()="Amt"]', $node);
        if ($amount === null || preg_match('/\A\d{1,15}(?:\.\d{1,5})?\z/D', $amount) !== 1) {
            return null;
        }

        return $this->text($xpath, './*[local-name()="CdtDbtInd"]', $node) === 'DBIT' ? '-' . $amount : $amount;
    }

    /**
     * The element matches of a query.
     *
     * @return list<DOMElement>
     */
    private static function nodes(DOMXPath $xpath, string $query, ?DOMNode $context): array
    {
        $out = [];
        foreach ($xpath->query($query, $context) ?: [] as $node) {
            if ($node instanceof DOMElement) {
                $out[] = $node;
            }
        }

        return $out;
    }
}
