<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Psr\Log\AbstractLogger;
use Stringable;

use function array_map;
use function get_debug_type;
use function is_string;

/**
 * PSR-3 logger that records `[level, message, context]`.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{string, string, array<mixed>}> */
    public array $records = [];

    /**
     * @param array<mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [is_string($level) ? $level : get_debug_type($level), (string) $message, $context];
    }

    /**
     * `level: message` of every record.
     *
     * @return list<string>
     */
    public function lines(): array
    {
        return array_map(static fn (array $r): string => $r[0] . ': ' . $r[1], $this->records);
    }
}
