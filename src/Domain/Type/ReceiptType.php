<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Document\Invoice;
use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Document\Receipt;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Domain\Validation\ValidationReport;

use function count;
use function is_array;
use function preg_match;

/**
 * Till receipts and simplified invoices (`receipt`); amounts include tax. Checks: line amount = quantity × unit price;
 * lines add up to the total; each tax = base × rate; taxes add up to the tax total, which does not exceed the total;
 * merchant tax id; date present.
 */
final class ReceiptType extends AbstractDocumentType
{
    /** Type name. */
    public const NAME = 'receipt';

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
        $line                     = Schema::line();
        $properties               = is_array($line['properties'] ?? null) ? $line['properties'] : [];
        $properties['amount']     = Schema::amount('Line amount including tax.');
        $properties['unit_price'] = Schema::amount('Unit price including tax.');
        $line['properties']       = $properties;

        return Schema::object([
            'merchant'       => Schema::party('The shop or business that issued the receipt.'),
            'number'         => Schema::text('Receipt or ticket number.'),
            'date'           => Schema::date('Purchase date.'),
            'currency'       => Schema::text('ISO 4217 currency code.'),
            'lines'          => Schema::list($line, 'Purchased items in order.'),
            'taxes'          => Schema::list(Schema::tax(), 'Tax breakdown, one entry per rate.'),
            'tax_total'      => Schema::amount('Total tax included.'),
            'total'          => Schema::amount('Total paid.'),
            'payment_method' => Schema::choice(['cash', 'card', 'transfer', 'other'], 'How it was paid.'),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function instructions(): string
    {
        return 'Extract the receipt in the attached document into the JSON schema. Copy values exactly as printed; use null for anything that is not printed or not legible, never guess. Amounts include tax, as decimal strings with a dot. Dates as YYYY-MM-DD.';
    }

    /**
     * {@inheritDoc}
     */
    public function findFields(string $text): array
    {
        $ids = $this->findTaxIds($text);

        return [
            'merchant'       => ['tax_id' => $ids[0] ?? null],
            'number'         => preg_match('/(?:ticket|factura\s+simplificada|receipt|n[º°o]\.?\s*(?:ticket|op))[^\n:#]{0,12}[:#]?\s*([A-Z0-9][A-Z0-9\/._-]{2,30})/iu', $text, $m) === 1 ? $m[1] : null,
            'date'           => $this->findDate($text, 'fecha|date'),
            'currency'       => $this->findCurrency($text),
            'tax_total'      => $this->findAmountAfter($text, 'total\s+iva|cuota|iva\s+\d{1,2}\s*%|\biva\b|\bvat\b'),
            'total'          => $this->findAmountAfter($text, 'total\s+a\s+pagar|importe\s+total|total\s+€|\btotal\b'),
            'payment_method' => preg_match('/tarjeta|visa|mastercard|card/iu', $text) === 1 ? 'card' : (preg_match('/efectivo|cash/iu', $text) === 1 ? 'cash' : null),
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function normalise(array $fields): array
    {
        return Receipt::fromArray($fields)->toArray();
    }

    /**
     * {@inheritDoc}
     */
    public function validate(array $payload, array $engineConfidence, float $defaultConfidence): ValidationReport
    {
        $receipt    = Receipt::fromArray($payload);
        $confidence = $this->baseConfidence($payload, $engineConfidence, $defaultConfidence);
        $issues     = [];

        foreach (['date', 'total'] as $required) {
            if (($payload[$required] ?? null) === null) {
                $issues[] = Issue::error('FIELD_MISSING', $required);
            }
        }
        if ($receipt->currency === null) {
            $issues[] = Issue::warning('CURRENCY_MISSING', 'currency');
        }
        foreach ($receipt->lines as $i => $line) {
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
        if ($sum instanceof Decimal && $receipt->total instanceof Decimal) {
            if ($sum->near($receipt->total, $this->tolerance(count($lines)))) {
                $this->confirm($confidence, ['total']);
            } else {
                $issues[] = Issue::error('LINES_SUM_MISMATCH', 'total');
            }
        }
        foreach ($receipt->taxes as $i => $tax) {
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
        if ($taxSum instanceof Decimal && $receipt->taxTotal instanceof Decimal) {
            if ($taxSum->near($receipt->taxTotal, $this->tolerance(count($taxes)))) {
                $this->confirm($confidence, ['tax_total']);
            } else {
                $issues[] = Issue::error('TAX_TOTAL_MISMATCH', 'tax_total');
            }
        }
        if ($receipt->taxTotal instanceof Decimal && $receipt->total instanceof Decimal && $receipt->taxTotal->units > $receipt->total->units && !$receipt->total->isNegative()) {
            $issues[] = Issue::error('TAX_EXCEEDS_TOTAL', 'tax_total');
        }

        $issues = [...$issues, ...$this->checkParty($receipt->merchant, 'merchant', $confidence)];

        return new ValidationReport($issues, $confidence);
    }

    /**
     * {@inheritDoc}
     */
    public function parties(array $payload): array
    {
        $receipt = Receipt::fromArray($payload);

        return array_filter(['merchant' => $receipt->merchant], static fn (Party $p): bool => !$p->isEmpty());
    }

    /**
     * {@inheritDoc}
     */
    public function csvTables(): array
    {
        return [
            'header' => ['number', 'date', 'currency', 'merchant_name', 'merchant_tax_id', 'merchant_iban', 'merchant_email', 'merchant_country', 'tax_total', 'total', 'payment_method'],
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
                'number'   => $this->cell($payload['number'] ?? null),
                'date'     => $this->cell($payload['date'] ?? null),
                'currency' => $this->cell($payload['currency'] ?? null),
                ...$this->partyCells($payload, 'merchant'),
                'tax_total'      => $this->cell($payload['tax_total'] ?? null),
                'total'          => $this->cell($payload['total'] ?? null),
                'payment_method' => $this->cell($payload['payment_method'] ?? null),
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
            'number', 'date', 'currency', 'merchant.name', 'merchant.tax_id', 'merchant.iban', 'merchant.email', 'merchant.country', 'tax_total', 'total', 'payment_method',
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
        return ['date', 'currency', 'merchant.name', 'total'];
    }

    /**
     * {@inheritDoc}
     */
    public function hydrate(array $payload): Receipt
    {
        return Receipt::fromArray($payload);
    }
}
