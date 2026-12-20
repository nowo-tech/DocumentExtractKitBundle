<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Document\Invoice;
use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Domain\Validation\ValidationReport;

use function count;
use function preg_match;

/**
 * Invoices and credit notes (`invoice`). Checks: line amount = quantity × unit price; lines add up to the subtotal;
 * each tax = base × rate; taxes add up to the tax total; subtotal + tax − withholding = total; issuer / recipient tax
 * ids and IBAN; issue date present and due date not before it; credit notes name the corrected invoice.
 */
final class InvoiceType extends AbstractDocumentType
{
    /** Type name. */
    public const NAME = 'invoice';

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
    public function schemaVersion(): int
    {
        return 1;
    }

    /**
     * {@inheritDoc}
     */
    public function jsonSchema(): array
    {
        return Schema::object([
            'kind'             => Schema::choice(['invoice', 'credit_note'], 'credit_note for a corrective invoice / credit note, else invoice.'),
            'number'           => Schema::text('Invoice number as printed.'),
            'issue_date'       => Schema::date('Issue date.'),
            'due_date'         => Schema::date('Payment due date.'),
            'currency'         => Schema::text('ISO 4217 currency code.'),
            'issuer'           => Schema::party('Who issued the invoice (seller).'),
            'recipient'        => Schema::party('Who receives the invoice (buyer).'),
            'lines'            => Schema::list(Schema::line(), 'Invoice lines in order.'),
            'taxes'            => Schema::list(Schema::tax(), 'One entry per tax rate.'),
            'subtotal'         => Schema::amount('Sum of the lines before tax.'),
            'tax_total'        => Schema::amount('Total tax.'),
            'withholding'      => Schema::amount('Income tax withheld, as a positive amount.'),
            'total'            => Schema::amount('Total to pay.'),
            'corrected_number' => Schema::text('For a credit note: number of the invoice it corrects.'),
            'order_number'     => Schema::text('Number of the purchase order the invoice refers to, when printed.'),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function instructions(): string
    {
        return 'Extract the invoice or credit note in the attached document into the JSON schema. Copy values exactly as printed; use null for anything that is not printed or not legible, never guess or compute a value that is not printed. Amounts as decimal strings with a dot. Dates as YYYY-MM-DD.';
    }

    /**
     * {@inheritDoc}
     */
    public function findFields(string $text): array
    {
        $ids    = $this->findTaxIds($text);
        $fields = [
            'kind'         => preg_match('/rectificativ|credit\s*note|abono/iu', $text) === 1 ? 'credit_note' : 'invoice',
            'number'       => preg_match('/(?:factura|invoice)[^\n:#]{0,20}(?:n[º°o.]*|number|num\.?|#)\s*[:#]?\s*([A-Z0-9][A-Z0-9\/._-]{0,30})/iu', $text, $m) === 1 ? $m[1] : null,
            'issue_date'   => $this->findDate($text, 'fecha(?:\s+de)?\s+(?:factura|emisi[oó]n|expedici[oó]n)|fecha|invoice\s+date|date'),
            'due_date'     => $this->findDate($text, 'vencimiento|due\s+date') ?? null,
            'currency'     => $this->findCurrency($text),
            'issuer'       => ['tax_id' => $ids[0] ?? null, 'iban' => $this->findIban($text)],
            'recipient'    => ['tax_id' => $ids[1] ?? null],
            'subtotal'     => $this->findAmountAfter($text, 'base\s+imponible|subtotal|importe\s+neto'),
            'tax_total'    => $this->findAmountAfter($text, 'total\s+iva|cuota\s+iva|iva\s+\d{1,2}\s*%|total\s+vat|\bvat\b'),
            'withholding'  => $this->findAmountAfter($text, 'retenci[oó]n|irpf|withholding'),
            'total'        => $this->findAmountAfter($text, 'total\s+factura|total\s+a\s+pagar|importe\s+total|total\s+due|\btotal\b'),
            'order_number' => preg_match('/(?:su\s+pedido|n[º°o.]*\s*(?:de\s+)?pedido|purchase\s+order|\bP\.?O\.?(?=[\s:#]))\s*(?:n[º°o.]*|number|#)?\s*[:#]?\s*([A-Z0-9][A-Z0-9\/._-]{0,30})/iu', $text, $po) === 1 ? $po[1] : null,
        ];
        if ($fields['due_date'] === $fields['issue_date']) {
            $fields['due_date'] = null;
        }

        return $fields;
    }

    /**
     * {@inheritDoc}
     */
    public function normalise(array $fields): array
    {
        return Invoice::fromArray($fields)->toArray();
    }

    /**
     * {@inheritDoc}
     */
    public function validate(array $payload, array $engineConfidence, float $defaultConfidence): ValidationReport
    {
        $invoice    = Invoice::fromArray($payload);
        $confidence = $this->baseConfidence($payload, $engineConfidence, $defaultConfidence);
        $issues     = [];

        foreach (['number', 'issue_date', 'total'] as $required) {
            if (($payload[$required] ?? null) === null) {
                $issues[] = Issue::error('FIELD_MISSING', $required);
            }
        }
        if ($invoice->currency === null) {
            $issues[] = Issue::warning('CURRENCY_MISSING', 'currency');
        }

        foreach ($invoice->lines as $i => $line) {
            if ($line->quantity !== null && $line->unitPrice !== null && $line->amount !== null) {
                if ($line->quantity->times($line->unitPrice)->near($line->amount, Decimal::of(self::CENT))) {
                    $this->confirm($confidence, ["lines.{$i}.quantity", "lines.{$i}.unit_price", "lines.{$i}.amount"]);
                } else {
                    $issues[] = Issue::error('LINE_AMOUNT_MISMATCH', "lines.{$i}.amount");
                }
            }
        }
        $lines = $this->items($payload, 'lines');
        $sum   = $this->sum($lines, 'amount');
        if ($sum instanceof Decimal && $invoice->subtotal instanceof Decimal) {
            if ($sum->near($invoice->subtotal, $this->tolerance(count($lines)))) {
                $this->confirm($confidence, ['subtotal']);
            } else {
                $issues[] = Issue::error('LINES_SUM_MISMATCH', 'subtotal');
            }
        }

        foreach ($invoice->taxes as $i => $tax) {
            if ($tax->rate !== null && $tax->base !== null && $tax->amount !== null) {
                if ($tax->base->percent($tax->rate)->near($tax->amount, Decimal::of(self::CENT))) {
                    $this->confirm($confidence, ["taxes.{$i}.rate", "taxes.{$i}.base", "taxes.{$i}.amount"]);
                } else {
                    $issues[] = Issue::error('TAX_AMOUNT_MISMATCH', "taxes.{$i}.amount");
                }
            }
        }
        $taxes  = $this->items($payload, 'taxes');
        $taxSum = $this->sum($taxes, 'amount');
        if ($taxSum instanceof Decimal && $invoice->taxTotal instanceof Decimal) {
            if ($taxSum->near($invoice->taxTotal, $this->tolerance(count($taxes)))) {
                $this->confirm($confidence, ['tax_total']);
            } else {
                $issues[] = Issue::error('TAX_TOTAL_MISMATCH', 'tax_total');
            }
        }
        $baseSum = $this->sum($taxes, 'base');
        if ($baseSum instanceof Decimal && $invoice->subtotal instanceof Decimal && !$baseSum->near($invoice->subtotal, $this->tolerance(count($taxes)))) {
            $issues[] = Issue::warning('TAX_BASE_MISMATCH', 'subtotal');
        }

        if ($invoice->subtotal instanceof Decimal && $invoice->total instanceof Decimal) {
            $expected = $invoice->subtotal->plus($invoice->taxTotal ?? Decimal::zero())->minus($invoice->withholding ?? Decimal::zero());
            if ($expected->near($invoice->total, $this->tolerance(3))) {
                $this->confirm($confidence, ['subtotal', 'tax_total', 'withholding', 'total']);
            } else {
                $issues[] = Issue::error('TOTAL_MISMATCH', 'total');
            }
        }

        if ($invoice->dueDate !== null && $invoice->issueDate !== null && $invoice->dueDate < $invoice->issueDate) {
            $issues[] = Issue::error('DUE_BEFORE_ISSUE', 'due_date');
        }
        if ($invoice->isCreditNote() && $invoice->correctedNumber === null) {
            $issues[] = Issue::warning('CORRECTED_INVOICE_MISSING', 'corrected_number');
        }
        if (!$invoice->isCreditNote() && $invoice->total instanceof Decimal && $invoice->total->isNegative()) {
            $issues[] = Issue::warning('NEGATIVE_TOTAL', 'total');
        }
        if ($invoice->issuer->taxId === null) {
            $issues[] = Issue::warning('FIELD_MISSING', 'issuer.tax_id');
        }

        $issues = [...$issues, ...$this->checkParty($invoice->issuer, 'issuer', $confidence), ...$this->checkParty($invoice->recipient, 'recipient', $confidence)];

        return new ValidationReport($issues, $confidence);
    }

    /**
     * {@inheritDoc}
     */
    public function parties(array $payload): array
    {
        $invoice = Invoice::fromArray($payload);

        return array_filter(['issuer' => $invoice->issuer, 'recipient' => $invoice->recipient], static fn (Party $p): bool => !$p->isEmpty());
    }

    /**
     * {@inheritDoc}
     */
    public function csvTables(): array
    {
        return [
            'header' => ['kind', 'number', 'issue_date', 'due_date', 'currency', 'issuer_name', 'issuer_tax_id', 'issuer_iban', 'issuer_email', 'issuer_country', 'recipient_name', 'recipient_tax_id', 'recipient_iban', 'recipient_email', 'recipient_country', 'subtotal', 'tax_total', 'withholding', 'total', 'corrected_number', 'order_number'],
            'lines'  => ['position', 'description', 'quantity', 'unit_price', 'tax_rate', 'amount'],
            'taxes'  => ['position', 'rate', 'base', 'amount'],
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function csvRows(string $table, array $payload): array
    {
        return match ($table) {
            'header' => [[
                'kind'       => $this->cell($payload['kind'] ?? null),
                'number'     => $this->cell($payload['number'] ?? null),
                'issue_date' => $this->cell($payload['issue_date'] ?? null),
                'due_date'   => $this->cell($payload['due_date'] ?? null),
                'currency'   => $this->cell($payload['currency'] ?? null),
                ...$this->partyCells($payload, 'issuer'),
                ...$this->partyCells($payload, 'recipient'),
                'subtotal'         => $this->cell($payload['subtotal'] ?? null),
                'tax_total'        => $this->cell($payload['tax_total'] ?? null),
                'withholding'      => $this->cell($payload['withholding'] ?? null),
                'total'            => $this->cell($payload['total'] ?? null),
                'corrected_number' => $this->cell($payload['corrected_number'] ?? null),
                'order_number'     => $this->cell($payload['order_number'] ?? null),
            ]],
            'lines' => $this->listRows($payload, 'lines', ['description', 'quantity', 'unit_price', 'tax_rate', 'amount']),
            'taxes' => $this->listRows($payload, 'taxes', ['rate', 'base', 'amount']),
            default => [],
        };
    }

    /**
     * {@inheritDoc}
     */
    public function editableFields(): array
    {
        return [
            'kind', 'number', 'issue_date', 'due_date', 'currency',
            'issuer.name', 'issuer.tax_id', 'issuer.iban', 'issuer.email', 'issuer.country', 'recipient.name', 'recipient.tax_id', 'recipient.iban', 'recipient.email', 'recipient.country',
            'subtotal', 'tax_total', 'withholding', 'total', 'corrected_number', 'order_number',
            'lines.*.description', 'lines.*.quantity', 'lines.*.unit_price', 'lines.*.tax_rate', 'lines.*.amount',
            'taxes.*.rate', 'taxes.*.base', 'taxes.*.amount',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function editableCollections(): array
    {
        return ['lines' => Invoice::MAX_LINES, 'taxes' => Invoice::MAX_TAXES];
    }

    /**
     * {@inheritDoc}
     */
    public function autoApprovalFields(): array
    {
        return ['number', 'issue_date', 'currency', 'issuer.name', 'issuer.tax_id', 'total'];
    }

    /**
     * {@inheritDoc}
     */
    public function hydrate(array $payload): Invoice
    {
        return Invoice::fromArray($payload);
    }
}
