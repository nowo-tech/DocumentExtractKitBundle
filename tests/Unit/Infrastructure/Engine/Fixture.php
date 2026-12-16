<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine;

use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use PHPUnit\Framework\Assert;

use function dirname;
use function is_array;

/**
 * Builds engine inputs from the sample files under `tests/Fixtures/Files`.
 */
final class Fixture
{
    /**
     * Absolute path of a sample file.
     */
    public static function path(string $name): string
    {
        return dirname(__DIR__, 3) . '/Fixtures/Files/' . $name;
    }

    /**
     * An input reading a sample file.
     */
    public static function input(string $name, string $mediaType, int $pages = 1, ?string $text = null): ExtractionInput
    {
        return new ExtractionInput(new DocumentId('0190a1b2-c3d4-7e5f-8a6b-0123456789ab'), new TenantId('acme'), new ActorId('user-1'), $mediaType, self::path($name), $pages, [], $text);
    }

    /**
     * Narrows a decoded value to a map.
     *
     * @return array<array-key, mixed>
     */
    public static function section(mixed $value): array
    {
        Assert::assertIsArray($value);

        return $value;
    }

    /**
     * Narrows a decoded value to a list of maps.
     *
     * @return list<array<array-key, mixed>>
     */
    public static function rows(mixed $value): array
    {
        Assert::assertIsArray($value);
        $rows = [];
        foreach ($value as $row) {
            Assert::assertTrue(is_array($row));
            $rows[] = $row;
        }

        return $rows;
    }
}
