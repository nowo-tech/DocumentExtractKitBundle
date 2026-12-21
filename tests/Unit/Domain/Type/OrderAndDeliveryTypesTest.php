<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Document\DeliveryLine;
use Nowo\DocumentExtractKitBundle\Domain\Document\DeliveryNote;
use Nowo\DocumentExtractKitBundle\Domain\Document\OrderLine;
use Nowo\DocumentExtractKitBundle\Domain\Document\PurchaseOrder;
use Nowo\DocumentExtractKitBundle\Domain\Type\DeliveryNoteType;
use Nowo\DocumentExtractKitBundle\Domain\Type\PurchaseOrderType;
use Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Fixtures\Dig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function array_replace;

/**
 * Purchase order and delivery note types (0.2.1, S8): schema, text finders, validation, parties, CSV and the
 * material fields of the auto-approval.
 */
#[CoversClass(PurchaseOrderType::class)]
#[CoversClass(DeliveryNoteType::class)]
#[CoversClass(PurchaseOrder::class)]
#[CoversClass(OrderLine::class)]
#[CoversClass(DeliveryNote::class)]
#[CoversClass(DeliveryLine::class)]
final class OrderAndDeliveryTypesTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function order(): array
    {
        return (new PurchaseOrderType())->normalise([
            'number'   => 'PO-7', 'issue_date' => '2026-02-01', 'delivery_date' => '2026-02-10', 'currency' => 'eur',
            'buyer'    => ['name' => 'Client', 'tax_id' => '12345678Z'],
            'supplier' => ['name' => 'Acme', 'tax_id' => 'A58818501', 'iban' => 'ES7620770024003102575766'],
            'lines'    => [['code' => 'W-1', 'description' => 'Widget', 'quantity' => '4', 'unit_price' => '2.50', 'amount' => '10.00'], ['description' => 'Bolt', 'quantity' => '2', 'unit_price' => '1.00', 'amount' => '2.00']],
            'subtotal' => '12.00', 'tax_total' => '2.52', 'total' => '14.52',
        ]);
    }

    /** @return array<string, mixed> */
    private static function note(): array
    {
        return (new DeliveryNoteType())->normalise([
            'number'   => 'DN-3', 'order_number' => 'PO-7', 'delivery_date' => '2026-02-09',
            'supplier' => ['name' => 'Acme', 'tax_id' => 'A58818501'], 'customer' => ['name' => 'Client', 'tax_id' => '12345678Z'],
            'lines'    => [['code' => 'W-1', 'description' => 'Widget', 'quantity' => '4', 'unit' => 'pcs']],
        ]);
    }

    #[Test]
    public function thePurchaseOrderType(): void
    {
        $type = new PurchaseOrderType();
        self::assertSame(['purchase_order', 1], [$type->name(), $type->schemaVersion()]);
        self::assertStringContainsString('purchase order', $type->instructions());
        self::assertSame('array', Dig::at($type->jsonSchema(), 'properties', 'lines', 'type'));
        self::assertContains('lines.*.unit_price', $type->editableFields());
        self::assertSame(['lines' => PurchaseOrder::MAX_LINES], $type->editableCollections());
        self::assertContains('supplier.name', $type->autoApprovalFields());

        $good = self::order();
        self::assertSame('EUR', $good['currency']);
        $report = $type->validate($good, [], 0.8);
        self::assertSame([], $report->codes());
        self::assertSame(0.97, $report->fieldConfidence['total']);
        self::assertSame(['buyer', 'supplier'], array_keys($type->parties($good)));
        self::assertSame([], $type->parties([]));
        self::assertEquals(PurchaseOrder::fromArray($good), $type->hydrate($good));
        self::assertSame($good, PurchaseOrder::fromArray($good)->toArray());

        $bad = array_replace($good, [
            'lines'    => [['code' => 'W-1', 'description' => 'Widget', 'quantity' => '4', 'unit_price' => '2.50', 'amount' => '11.00'], ['code' => null, 'description' => 'Bolt', 'quantity' => null, 'unit_price' => '1.00', 'amount' => '2.00']],
            'subtotal' => '99.00', 'total' => '1.00', 'delivery_date' => '2026-01-01',
        ]);
        self::assertSame(['LINE_AMOUNT_MISMATCH', 'FIELD_MISSING', 'LINES_SUM_MISMATCH', 'TOTAL_MISMATCH', 'DELIVERY_BEFORE_ISSUE'], $type->validate($bad, [], 0.8)->codes());
        self::assertSame(['FIELD_MISSING', 'FIELD_MISSING', 'CURRENCY_MISSING', 'FIELD_MISSING', 'NO_LINES'], $type->validate($type->normalise([]), [], 0.8)->codes());

        $tables = $type->csvTables();
        self::assertSame(['header', 'lines'], array_keys($tables));
        $header = $type->csvRows('header', $good);
        self::assertSame($tables['header'], array_keys($header[0]));
        self::assertSame('A58818501', Dig::at($header, 0, 'supplier_tax_id'));
        $lines = $type->csvRows('lines', $good);
        self::assertSame($tables['lines'], array_keys($lines[0]));
        self::assertSame('W-1', Dig::at($lines, 0, 'code'));
        self::assertSame([], $type->csvRows('taxes', $good));

        $found = $type->findFields("PEDIDO DE COMPRA Nº: PO-2026/15\nFecha pedido: 03/02/2026\nFecha de entrega: 10/02/2026\nNIF 12345678Z\nCIF A58818501\nBase imponible 100,00\nTotal IVA 21,00\nTotal pedido 121,00 EUR");
        self::assertSame('PO-2026/15', $found['number']);
        self::assertSame('2026-02-10', $found['delivery_date']);
        self::assertSame(['tax_id' => '12345678Z'], $found['buyer']);
        self::assertSame(['tax_id' => 'A58818501'], $found['supplier']);
        self::assertSame('121.00', $found['total']);
        self::assertSame('EUR', $found['currency']);
        $empty = $type->findFields('nothing');
        self::assertNull($empty['number']);
        self::assertNull(Dig::at($empty, 'buyer', 'tax_id'));
    }

    #[Test]
    public function theDeliveryNoteType(): void
    {
        $type = new DeliveryNoteType();
        self::assertSame(['delivery_note', 1], [$type->name(), $type->schemaVersion()]);
        self::assertStringContainsString('delivery note', $type->instructions());
        self::assertSame(['lines' => DeliveryNote::MAX_LINES], $type->editableCollections());
        self::assertSame('array', Dig::at($type->jsonSchema(), 'properties', 'lines', 'type'));
        self::assertSame([['code' => null, 'description' => null, 'quantity' => null, 'unit' => null]], DeliveryNote::fromArray(['lines' => ['x']])->toArray()['lines']);
        self::assertSame([['code' => null, 'description' => null, 'quantity' => null, 'unit_price' => null, 'amount' => null]], PurchaseOrder::fromArray(['lines' => ['x']])->toArray()['lines']);
        self::assertContains('lines.*.unit', $type->editableFields());
        self::assertSame(['number', 'order_number', 'delivery_date', 'supplier.name', 'lines.*.quantity'], $type->autoApprovalFields());

        $good = self::note();
        self::assertSame([], $type->validate($good, [], 0.8)->codes());
        self::assertSame(['supplier', 'customer'], array_keys($type->parties($good)));
        self::assertEquals(DeliveryNote::fromArray($good), $type->hydrate($good));
        self::assertSame($good, DeliveryNote::fromArray($good)->toArray());

        $bad = array_replace($good, ['lines' => [
            ['code' => 'W-1', 'description' => 'Widget', 'quantity' => '4', 'unit' => 'pcs'],
            ['code' => null, 'description' => 'Return', 'quantity' => '-1', 'unit' => null],
            ['code' => null, 'description' => 'Unknown', 'quantity' => null, 'unit' => null],
        ]]);
        self::assertSame(['NEGATIVE_QUANTITY', 'FIELD_MISSING'], $type->validate($bad, [], 0.8)->codes());
        self::assertSame(['FIELD_MISSING', 'FIELD_MISSING', 'FIELD_MISSING', 'FIELD_MISSING', 'NO_LINES'], $type->validate($type->normalise([]), [], 0.8)->codes());

        $tables = $type->csvTables();
        $header = $type->csvRows('header', $good);
        self::assertSame($tables['header'], array_keys($header[0]));
        self::assertSame('PO-7', Dig::at($header, 0, 'order_number'));
        $lines = $type->csvRows('lines', $good);
        self::assertSame($tables['lines'], array_keys($lines[0]));
        self::assertSame('pcs', Dig::at($lines, 0, 'unit'));
        self::assertSame([], $type->csvRows('other', $good));

        $found = $type->findFields("ALBARÁN Nº: AB-991\nSu pedido: PO-7\nFecha de entrega: 09/02/2026\nCIF A58818501\nNIF 12345678Z");
        self::assertSame('AB-991', $found['number']);
        self::assertSame('PO-7', $found['order_number']);
        self::assertSame('2026-02-09', $found['delivery_date']);
        self::assertSame(['tax_id' => 'A58818501'], $found['supplier']);
        $empty = $type->findFields('nothing');
        self::assertNull($empty['number']);
        self::assertNull($empty['order_number']);
    }
}
