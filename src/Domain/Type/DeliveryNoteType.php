<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Document\DeliveryNote;
use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Domain\Validation\ValidationReport;

use function array_filter;
use function preg_match;

/**
 * Delivery notes (`delivery_note`, 0.2.1). Checks: number and delivery date present; the purchase order number
 * present (a warning: the three-way match needs it); every line has a quantity, none negative; supplier and customer
 * tax ids and IBAN; a supplier is named. A delivery note has no prices.
 */
final class DeliveryNoteType extends AbstractDocumentType
{
    /** Type name. */
    public const NAME = 'delivery_note';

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
            'number'        => Schema::text('Delivery note number as printed.'),
            'order_number'  => Schema::text('Number of the purchase order this delivery belongs to, as printed.'),
            'delivery_date' => Schema::date('Delivery date.'),
            'supplier'      => Schema::party('Who delivers the goods (the seller).'),
            'customer'      => Schema::party('Who receives the goods (the buyer).'),
            'lines'         => Schema::list(Schema::object([
                'code'        => Schema::text('Item code, SKU or reference as printed.'),
                'description' => Schema::text('Item description.'),
                'quantity'    => Schema::amount('Quantity delivered.'),
                'unit'        => Schema::text('Unit of the quantity as printed (units, kg, m…).'),
            ]), 'Delivered lines in order.'),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function instructions(): string
    {
        return 'Extract the delivery note in the attached document into the JSON schema. Copy values exactly as printed; use null for anything that is not printed or not legible, never guess a value that is not printed. Quantities as decimal strings with a dot. Dates as YYYY-MM-DD.';
    }

    /**
     * {@inheritDoc}
     */
    public function findFields(string $text): array
    {
        $ids = $this->findTaxIds($text);

        return [
            'number'        => preg_match('/(?:albar[aá]n|delivery\s+note|packing\s+slip)[^\n:#]{0,20}(?:n[º°o.]*|number|num\.?|#)\s*[:#]?\s*([A-Z0-9][A-Z0-9\/._-]{0,30})/iu', $text, $m) === 1 ? $m[1] : null,
            'order_number'  => preg_match('/(?:su\s+pedido|pedido|purchase\s+order|order)\s*(?:n[º°o.]*|number|#)?\s*[:#]\s*([A-Z0-9][A-Z0-9\/._-]{0,30})/iu', $text, $po) === 1 ? $po[1] : null,
            'delivery_date' => $this->findDate($text, 'fecha(?:\s+(?:de\s+)?entrega)?|delivery\s+date|date'),
            'supplier'      => ['tax_id' => $ids[0] ?? null],
            'customer'      => ['tax_id' => $ids[1] ?? null],
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function normalise(array $fields): array
    {
        return DeliveryNote::fromArray($fields)->toArray();
    }

    /**
     * {@inheritDoc}
     */
    public function validate(array $payload, array $engineConfidence, float $defaultConfidence): ValidationReport
    {
        $note       = DeliveryNote::fromArray($payload);
        $confidence = $this->baseConfidence($payload, $engineConfidence, $defaultConfidence);
        $issues     = [];

        foreach (['number', 'delivery_date'] as $required) {
            if (($payload[$required] ?? null) === null) {
                $issues[] = Issue::error('FIELD_MISSING', $required);
            }
        }
        if ($note->orderNumber === null) {
            $issues[] = Issue::warning('FIELD_MISSING', 'order_number');
        }
        if ($note->supplier->name === null && $note->supplier->taxId === null) {
            $issues[] = Issue::warning('FIELD_MISSING', 'supplier.name');
        }
        if ($note->lines === []) {
            $issues[] = Issue::warning('NO_LINES', 'lines');
        }
        foreach ($note->lines as $i => $line) {
            if ($line->quantity === null) {
                $issues[] = Issue::warning('FIELD_MISSING', "lines.{$i}.quantity");
            } elseif ($line->quantity->isNegative()) {
                $issues[] = Issue::error('NEGATIVE_QUANTITY', "lines.{$i}.quantity");
            }
        }

        $issues = [...$issues, ...$this->checkParty($note->supplier, 'supplier', $confidence), ...$this->checkParty($note->customer, 'customer', $confidence)];

        return new ValidationReport($issues, $confidence);
    }

    /**
     * {@inheritDoc}
     */
    public function parties(array $payload): array
    {
        $note = DeliveryNote::fromArray($payload);

        return array_filter(['supplier' => $note->supplier, 'customer' => $note->customer], static fn (Party $p): bool => !$p->isEmpty());
    }

    /**
     * {@inheritDoc}
     */
    public function csvTables(): array
    {
        return [
            'header' => ['number', 'order_number', 'delivery_date', 'supplier_name', 'supplier_tax_id', 'supplier_iban', 'supplier_email', 'supplier_country', 'customer_name', 'customer_tax_id', 'customer_iban', 'customer_email', 'customer_country'],
            'lines'  => ['position', 'code', 'description', 'quantity', 'unit'],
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
                'order_number'  => $this->cell($payload['order_number'] ?? null),
                'delivery_date' => $this->cell($payload['delivery_date'] ?? null),
                ...$this->partyCells($payload, 'supplier'),
                ...$this->partyCells($payload, 'customer'),
            ]],
            'lines' => $this->listRows($payload, 'lines', ['code', 'description', 'quantity', 'unit']),
            default => [],
        };
    }

    /**
     * {@inheritDoc}
     */
    public function editableFields(): array
    {
        return [
            'number', 'order_number', 'delivery_date',
            'supplier.name', 'supplier.tax_id', 'supplier.iban', 'supplier.email', 'supplier.country', 'customer.name', 'customer.tax_id', 'customer.iban', 'customer.email', 'customer.country',
            'lines.*.code', 'lines.*.description', 'lines.*.quantity', 'lines.*.unit',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function editableCollections(): array
    {
        return ['lines' => DeliveryNote::MAX_LINES];
    }

    /**
     * {@inheritDoc}
     */
    public function autoApprovalFields(): array
    {
        return ['number', 'order_number', 'delivery_date', 'supplier.name', 'lines.*.quantity'];
    }

    /**
     * {@inheritDoc}
     */
    public function hydrate(array $payload): DeliveryNote
    {
        return DeliveryNote::fromArray($payload);
    }
}
