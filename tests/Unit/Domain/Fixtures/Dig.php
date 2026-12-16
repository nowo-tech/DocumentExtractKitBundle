<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Fixtures;

use OutOfBoundsException;

use function array_key_exists;
use function is_array;
use function is_string;

/**
 * Typed access into and copy-on-write updates of nested arrays, so tests stay strictly typed.
 */
final class Dig
{
    public static function at(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                throw new OutOfBoundsException('No such key: ' . $key);
            }
            $value = $value[$key];
        }

        return $value;
    }

    public static function str(mixed $value, string|int ...$path): string
    {
        $found = self::at($value, ...$path);
        if (!is_string($found)) {
            throw new OutOfBoundsException('Not a string.');
        }

        return $found;
    }

    /** @return array<array-key, mixed> */
    public static function arr(mixed $value, string|int ...$path): array
    {
        $found = self::at($value, ...$path);
        if (!is_array($found)) {
            throw new OutOfBoundsException('Not an array.');
        }

        return $found;
    }

    /**
     * @template T of array<array-key, mixed>
     *
     * @param T $data
     * @param list<int|string> $path
     *
     * @return T
     */
    public static function set(array $data, array $path, mixed $value): array
    {
        /** @var T $result */
        $result = self::apply($data, $path, $value);

        return $result;
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    public static function merge(array $base, array $override): array
    {
        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive($base, $override);

        return $merged;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<int|string> $path
     *
     * @return array<array-key, mixed>
     */
    private static function apply(array $data, array $path, mixed $value): array
    {
        $key = array_shift($path);
        if ($key === null) {
            return $data;
        }
        if ($path === []) {
            $data[$key] = $value;

            return $data;
        }
        $child      = $data[$key] ?? [];
        $data[$key] = self::apply(is_array($child) ? $child : [], $path, $value);

        return $data;
    }
}
