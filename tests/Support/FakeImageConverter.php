<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Port\ImageConverterInterface;

use function file_get_contents;

/**
 * {@see ImageConverterInterface} for unit tests: returns fixed PNG bytes or throws a scripted failure; records the
 * paths it was given and the bytes it read there. Never decodes anything.
 */
final class FakeImageConverter implements ImageConverterInterface
{
    /** @var list<string> */
    public array $paths = [];

    /** @var list<string> */
    public array $read = [];

    public function __construct(public string $png = "\x89PNG\r\n\x1a\nfake", public ?EngineFailedException $failure = null, public bool $available = true)
    {
    }

    public function available(): bool
    {
        return $this->available;
    }

    public function toPng(string $path): string
    {
        $this->paths[] = $path;
        $this->read[]  = (string) file_get_contents($path);
        if ($this->failure instanceof EngineFailedException) {
            throw $this->failure;
        }

        return $this->png;
    }
}
