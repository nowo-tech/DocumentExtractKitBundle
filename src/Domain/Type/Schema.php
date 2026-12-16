<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Type;

use function array_keys;

/**
 * Builders of the JSON-schema subset structured outputs accept: closed objects whose properties are all required,
 * optional values as `anyOf [T, null]`, amounts as decimal strings (no numeric bounds).
 */
final class Schema
{
    /**
     * A closed object; every property is required (optional ones are nullable).
     *
     * @param array<string, array<string, mixed>> $properties
     *
     * @return array<string, mixed>
     */
    public static function object(array $properties, ?string $description = null): array
    {
        $schema = ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
        if ($description !== null) {
            $schema['description'] = $description;
        }

        return $schema;
    }

    /**
     * A nullable string.
     *
     * @return array<string, mixed>
     */
    public static function text(string $description): array
    {
        return ['anyOf' => [['type' => 'string'], ['type' => 'null']], 'description' => $description];
    }

    /**
     * A nullable decimal written as a string with a dot (`"1234.56"`, `"-12.00"`).
     *
     * @return array<string, mixed>
     */
    public static function amount(string $description): array
    {
        return self::text($description . ' Decimal string with a dot as separator, no thousands separator, negative with a leading minus.');
    }

    /**
     * A nullable date `YYYY-MM-DD`.
     *
     * @return array<string, mixed>
     */
    public static function date(string $description): array
    {
        return ['anyOf' => [['type' => 'string', 'format' => 'date'], ['type' => 'null']], 'description' => $description];
    }

    /**
     * A nullable value of a closed list.
     *
     * @param list<string> $values
     *
     * @return array<string, mixed>
     */
    public static function choice(array $values, string $description): array
    {
        return ['anyOf' => [['type' => 'string', 'enum' => $values], ['type' => 'null']], 'description' => $description];
    }

    /**
     * An array of items.
     *
     * @param array<string, mixed> $items
     *
     * @return array<string, mixed>
     */
    public static function list(array $items, string $description): array
    {
        return ['type' => 'array', 'items' => $items, 'description' => $description];
    }

    /**
     * The party object (name, tax id, IBAN, e-mail, country).
     *
     * @return array<string, mixed>
     */
    public static function party(string $description): array
    {
        return self::object([
            'name'    => self::text('Legal or trade name.'),
            'tax_id'  => self::text('Tax identification number as printed (NIF, CIF, NIE, VAT number).'),
            'iban'    => self::text('IBAN as printed.'),
            'email'   => self::text('E-mail address as printed.'),
            'country' => self::text('Country as an ISO 3166-1 alpha-2 code (ES, FR…).'),
        ], $description);
    }

    /**
     * The tax line object.
     *
     * @return array<string, mixed>
     */
    public static function tax(): array
    {
        return self::object([
            'rate'   => self::amount('Tax rate in percent (21 for 21 %).'),
            'base'   => self::amount('Taxable base of this rate.'),
            'amount' => self::amount('Tax amount of this rate.'),
        ]);
    }

    /**
     * The line object.
     *
     * @return array<string, mixed>
     */
    public static function line(): array
    {
        return self::object([
            'description' => self::text('Item or service description.'),
            'quantity'    => self::amount('Quantity.'),
            'unit_price'  => self::amount('Unit price before tax.'),
            'tax_rate'    => self::amount('Tax rate in percent.'),
            'amount'      => self::amount('Line amount before tax.'),
        ]);
    }
}
