<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;

use function array_values;
use function in_array;
use function preg_match;
use function sprintf;
use function usort;

/**
 * The extraction engines in cascade order: deterministic parsers first, then local and remote engines in the
 * configured preference (`routing.prefer`: `remote` tries an allowed remote engine before local OCR, `local` the other
 * way round). Within a kind, registration order (tag priority) is kept.
 */
final readonly class EngineRegistry
{
    /** @var list<DocumentExtractorInterface> */
    private array $engines;

    /**
     * @param iterable<DocumentExtractorInterface> $engines
     * @param list<string> $disabled engine names switched off by configuration
     *
     * @throws InvalidArgumentException on an invalid or duplicate engine name
     */
    public function __construct(iterable $engines, string $prefer = 'remote', array $disabled = [])
    {
        $list  = [];
        $names = [];
        $order = 0;
        foreach ($engines as $engine) {
            $name = $engine->name();
            if (preg_match('/\A[a-z][a-z0-9_]{0,31}\z/D', $name) !== 1 || isset($names[$name])) {
                throw new InvalidArgumentException(sprintf('Invalid or duplicate extraction engine name "%s".', $name));
            }
            $names[$name] = true;
            if (in_array($name, $disabled, true)) {
                continue;
            }
            $list[] = [$engine, $order++];
        }
        $rank = static fn (EngineKind $kind): int => match ($kind) {
            EngineKind::Parser => 0,
            EngineKind::Remote => $prefer === 'local' ? 2 : 1,
            EngineKind::Local  => $prefer === 'local' ? 1 : 2,
        };
        usort($list, static fn (array $a, array $b): int => [$rank($a[0]->kind()), $a[1]] <=> [$rank($b[0]->kind()), $b[1]]);
        $sorted = [];
        foreach ($list as [$engine]) {
            $sorted[] = $engine;
        }
        $this->engines = array_values($sorted);
    }

    /**
     * Engines in cascade order.
     *
     * @return list<DocumentExtractorInterface>
     */
    public function all(): array
    {
        return $this->engines;
    }
}
