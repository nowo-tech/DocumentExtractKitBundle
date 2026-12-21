<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Document\PurchaseOrder;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Domain\Validation\ValidationReport;

use function array_filter;
use function count;
use function preg_match;

/**
 * Purchase orders (`purchase_order`, 0.2.1). Checks: number and issue date present; line amount = quantity × unit
 * price; lines add up to the subtotal; subtotal + tax = total; buyer and supplier tax ids and IBAN; the expected
 * delivery date not before the issue date; a supplier is named (the three-way match needs it). A purchase order is a
 * proposal like any other document: the bundle never places or changes an order.
 */
final class PurchaseOrderType extends AbstractDocumentType
{
    /** Type name. */
    public const NAME = 'purchase_order';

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
            'number'        => Schema::text('Purchase order number as printed.'),
            'issue_date'    => Schema::date('Order date.'),
            'delivery_date' => Schema::date('Requested or expected delivery date.'),
            'currency'      => Schema::text('ISO 4217 currency code.'),
            'buyer'         => Schema::party('Who places the order (the customer).'),
            'supplier'      => Schema::party('Who is to deliver the order (the seller).'),
            'lines'         => Schema::list(Schema::object([
                'code'        => Schema::text('Item code, SKU or reference as printed.'),
                'description' => Schema::text('Item or service description.'),
                'quantity'    => Schema::amount('Quantity ordered.'),
                'unit_price'  => Schema::amount('Unit price before tax.'),
                'amount'      => Schema::amount('Line amount before tax.'),
            ]), 'Ordered lines in order.'),
            'subtotal'  => Schema::amount('Sum of the lines before tax.'),
            'tax_total' => Schema::amount('Total tax.'),
            'total'     => Schema::amount('Order total.'),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function instructions(): string
    {
        return 'Extract the purchase order in the attached document into the JSON schema. Copy values exactly as printed; use null for anything that is not printed or not legible, never guess or compute a value that is not printed. Amounts and quantities as decimal strings with a dot. Dates as YYYY-MM-DD.';
    }

    /**
     * {@inheritDoc}
     */
    public function findFields(string $text): array
    {
        $ids = $this->findTaxIds($text);

        return [
            'number'        => preg_match('/(?:pedido|purchase\s+order|orden\s+de\s+compra)[^\n:#]{0,20}(?:n[º°o.]*|number|num\.?|#)\s*[:#]?\s*([A-Z0-9][A-Z0-9\/._-]{0,30})/iu', $text, $m) === 1 ? $m[1] : null,
            'issue_date'    => $this->findDate($text, 'fecha(?:\s+(?:de\s+)?pedido)?|order\s+date|date'),
            'delivery_date' => $this->findDate($text, 'fecha\s+(?:de\s+)?entrega|delivery\s+date'),
            'currency'      => $this->findCurrency($text),
            'buyer'         => ['tax_id' => $ids[0] ?? null],
            'supplier'      => ['tax_id' => $ids[1] ?? null],
            'subtotal'      => $this->findAmountAfter($text, 'base\s+imponible|subtotal|importe\s+neto'),
            'tax_total'     => $this->findAmountAfter($text, 'total\s+iva|cuota\s+iva|total\s+vat|\bvat\b'),
            'total'         => $this->findAmountAfter($text, 'total\s+pedido|importe\s+total|order\s+total|\btotal\b'),
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function normalise(array $fields): array
    {
        return PurchaseOrder::fromArray($fields)->toArray();
    }

    /**
     * {@inheritDoc}
     */
    public function validate(array $payload, array $engineConfidence, float $defaultConfidence): ValidationReport
    {
        $order      = PurchaseOrder::fromArray($payload);
        $confidence = $this->baseConfidence($payload, $engineConfidence, $defaultConfidence);
        $issues     = [];

        foreach (['number', 'issue_date'] as $required) {
            if (($payload[$required] ?? null) === null) {
                $issues[] = Issue::error('FIELD_MISSING', $required);
            }
        }
        if ($order->currency === null) {
            $issues[] = Issue::warning('CURRENCY_MISSING', 'currency');
        }
        if ($order->supplier->name === null && $order->supplier->taxId === null) {
            $issues[] = Issue::warning('FIELD_MISSING', 'supplier.name');
        }
        if ($order->lines === []) {
            $issues[] = Issue::warning('NO_LINES', 'lines');
        }
        foreach ($order->lines as $i => $line) {
            if ($line->quantity === null) {
                $issues[] = Issue::warning('FIELD_MISSING', "lines.{$i}.quantity");
            }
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
        if ($sum instanceof Decimal && $order->subtotal instanceof Decimal) {
            if ($sum->near($order->subtotal, $this->tolerance(count($lines)))) {
                $this->confirm($confidence, ['subtotal']);
            } else {
                $issues[] = Issue::error('LINES_SUM_MISMATCH', 'subtotal');
            }
        }
        if ($order->subtotal instanceof Decimal && $order->total instanceof Decimal) {
            if ($order->subtotal->plus($order->taxTotal ?? Decimal::zero())->near($order->total, $this->tolerance(2))) {
                $this->confirm($confidence, ['subtotal', 'tax_total', 'total']);
            } else {
                $issues[] = Issue::error('TOTAL_MISMATCH', 'total');
            }
        }
        if ($order->deliveryDate !== null && $order->issueDate !== null && $order->deliveryDate < $order->issueDate) {
            $issues[] = Issue::error('DELIVERY_BEFORE_ISSUE', 'delivery_date');
        }

        $issues = [...$issues, ...$this->checkParty($order->buyer, 'buyer', $confidence), ...$this->checkParty($order->supplier, 'supplier', $confidence)];

        return new ValidationReport($issues, $confidence);
    }

    /**
     * {@inheritDoc}
     */
    public function parties(array $payload): array
    {
        $order = PurchaseOrder::fromArray($payload);

        return array_filter(['buyer' => $order->buyer, 'supplier' => $order->supplier], static fn (Party $p): bool => !$p->isEmpty());
    }

    /**
     * {@inheritDoc}
     */
    public function csvTables(): array
    {
        return [
            'header' => ['number', 'issue_date', 'delivery_date', 'currency', 'buyer_name', 'buyer_tax_id', 'buyer_iban', 'buyer_email', 'buyer_country', 'supplier_name', 'supplier_tax_id', 'supplier_iban', 'supplier_email', 'supplier_country', 'subtotal', 'tax_total', 'total'],
            'lines'  => ['position', 'code', 'description', 'quantity', 'unit_price', 'amount'],
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function csvRows(string $table, array $payload): array
    {
        return match ($table) {
            'header' => [[
                'number'        => $this->cell($payload['number'] ?? null),
                'issue_date'    => $this->cell($payload['issue_date'] ?? null),
                'delivery_date' => $this->cell($payload['delivery_date'] ?? null),
                'currency'      => $this->cell($payload['currency'] ?? null),
                ...$this->partyCells($payload, 'buyer'),
                ...$this->partyCells($payload, 'supplier'),
                'subtotal'  => $this->cell($payload['subtotal'] ?? null),
                'tax_total' => $this->cell($payload['tax_total'] ?? null),
                'total'     => $this->cell($payload['total'] ?? null),
            ]],
            'lines' => $this->listRows($payload, 'lines', ['code', 'description', 'quantity', 'unit_price', 'amount']),
            default => [],
        };
    }

    /**
     * {@inheritDoc}
     */
    public function editableFields(): array
    {
        return [
            'number', 'issue_date', 'delivery_date', 'currency',
            'buyer.name', 'buyer.tax_id', 'buyer.iban', 'buyer.email', 'buyer.country', 'supplier.name', 'supplier.tax_id', 'supplier.iban', 'supplier.email', 'supplier.country',
            'subtotal', 'tax_total', 'total',
            'lines.*.code', 'lines.*.description', 'lines.*.quantity', 'lines.*.unit_price', 'lines.*.amount',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function editableCollections(): array
    {
        return ['lines' => PurchaseOrder::MAX_LINES];
    }

    /**
     * {@inheritDoc}
     */
    public function autoApprovalFields(): array
    {
        return ['number', 'issue_date', 'currency', 'supplier.name', 'total', 'lines.*.quantity', 'lines.*.unit_price'];
    }

    /**
     * {@inheritDoc}
     */
    public function hydrate(array $payload): PurchaseOrder
    {
        return PurchaseOrder::fromArray($payload);
    }
}
