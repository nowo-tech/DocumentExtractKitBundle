<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Type;

use function array_is_list;
use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function mb_strlen;

/**
 * Strict check of a decoded engine answer against a document type's JSON schema, before any value is used: an answer
 * that does not have exactly the schema's shape is refused as a whole, so a model can neither add keys the bundle
 * does not know nor change a value's type. Supports the subset the bundle's schemas and structured outputs use:
 * `type` (one or a list of `object`, `array`, `string`, `number`, `integer`, `boolean`, `null`), `enum`, `anyOf`,
 * `properties`, `required`, `additionalProperties: false`, `items`, `maxItems`, `maxLength`. Other keywords
 * (`description`, `format`…) are not checked here: the type's normalise and validate steps check values.
 */
final class SchemaConformance
{
    /**
     * Whether `$value` has the shape of `$schema`.
     *
     * @param array<array-key, mixed> $schema
     */
    public static function matches(mixed $value, array $schema): bool
    {
        if (isset($schema['enum']) && is_array($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            return false;
        }
        if (isset($schema['anyOf']) && is_array($schema['anyOf'])) {
            $any = false;
            foreach ($schema['anyOf'] as $alternative) {
                if (is_array($alternative) && self::matches($value, $alternative)) {
                    $any = true;
                    break;
                }
            }
            if (!$any) {
                return false;
            }
        }
        if (!isset($schema['type'])) {
            return true;
        }
        foreach (is_array($schema['type']) ? $schema['type'] : [$schema['type']] as $type) {
            if (is_string($type) && self::ofType($value, $type, $schema)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$value` is of one JSON type (and, for containers and strings, meets that type's keywords).
     *
     * @param array<array-key, mixed> $schema
     */
    private static function ofType(mixed $value, string $type, array $schema): bool
    {
        return match ($type) {
            'object'  => is_array($value) && ($value === [] || !array_is_list($value)) && self::object($value, $schema),
            'array'   => is_array($value) && array_is_list($value) && self::list($value, $schema),
            'string'  => is_string($value) && (!isset($schema['maxLength']) || !is_int($schema['maxLength']) || mb_strlen($value) <= $schema['maxLength']),
            'number'  => is_int($value) || is_float($value),
            'integer' => is_int($value),
            'boolean' => is_bool($value),
            'null'    => $value === null,
            default   => false,
        };
    }

    /**
     * Required keys present, no key outside `properties` when `additionalProperties` is false, each value conforming.
     *
     * @param array<array-key, mixed> $value
     * @param array<array-key, mixed> $schema
     */
    private static function object(array $value, array $schema): bool
    {
        $properties = isset($schema['properties']) && is_array($schema['properties']) ? $schema['properties'] : [];
        foreach (isset($schema['required']) && is_array($schema['required']) ? $schema['required'] : [] as $required) {
            if ((!is_string($required) && !is_int($required)) || !array_key_exists($required, $value)) {
                return false;
            }
        }
        $closed = ($schema['additionalProperties'] ?? true) === false;
        foreach ($value as $key => $item) {
            if (!array_key_exists($key, $properties)) {
                if ($closed) {
                    return false;
                }
                continue;
            }
            if (is_array($properties[$key]) && !self::matches($item, $properties[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * At most `maxItems` items, each conforming to `items`.
     *
     * @param list<mixed> $value
     * @param array<array-key, mixed> $schema
     */
    private static function list(array $value, array $schema): bool
    {
        if (isset($schema['maxItems']) && is_int($schema['maxItems']) && $schema['maxItems'] < count($value)) {
            return false;
        }
        if (!isset($schema['items']) || !is_array($schema['items'])) {
            return true;
        }
        foreach ($value as $item) {
            if (!self::matches($item, $schema['items'])) {
                return false;
            }
        }

        return true;
    }
}
