<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Application\EngineRegistry;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Tests\Support\ScriptedExtractor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_map;

/**
 * Cascade order: parsers, then local before remote by default (remote first when preferred), registration order kept.
 */
#[CoversClass(EngineRegistry::class)]
final class EngineRegistryTest extends TestCase
{
    public function testPrefersLocalByDefault(): void
    {
        self::assertSame(['csv', 'ofx', 'ocr', 'pdf', 'claude', 'other'], self::names(new EngineRegistry(self::engines())));
    }

    public function testPrefersRemoteWhenConfigured(): void
    {
        self::assertSame(['csv', 'ofx', 'claude', 'other', 'ocr', 'pdf'], self::names(new EngineRegistry(self::engines(), 'remote')));
    }

    public function testSkipsDisabledEngines(): void
    {
        self::assertSame(['ofx', 'ocr', 'other'], self::names(new EngineRegistry(self::engines(), 'local', ['csv', 'pdf', 'claude'])));
    }

    public function testRefusesADuplicateName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"ocr"');
        new EngineRegistry([new ScriptedExtractor('ocr'), new ScriptedExtractor('ocr', EngineKind::Remote)]);
    }

    public function testRefusesAMalformedName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new EngineRegistry([new ScriptedExtractor('9ocr')]);
    }

    public function testRefusesADuplicateEvenWhenDisabled(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new EngineRegistry([new ScriptedExtractor('ocr'), new ScriptedExtractor('ocr')], 'local', ['ocr']);
    }

    /**
     * @return list<ScriptedExtractor>
     */
    private static function engines(): array
    {
        return [
            new ScriptedExtractor('claude', EngineKind::Remote),
            new ScriptedExtractor('ocr', EngineKind::Local),
            new ScriptedExtractor('csv', EngineKind::Parser),
            new ScriptedExtractor('pdf', EngineKind::Local),
            new ScriptedExtractor('other', EngineKind::Remote),
            new ScriptedExtractor('ofx', EngineKind::Parser),
        ];
    }

    /**
     * @return list<string>
     */
    private static function names(EngineRegistry $registry): array
    {
        return array_map(static fn (DocumentExtractorInterface $e): string => $e->name(), $registry->all());
    }
}
