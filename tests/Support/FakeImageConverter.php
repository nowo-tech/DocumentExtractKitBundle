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

    /** A PNG header of 64 x 48 pixels (signature and `IHDR`; never decoded). */
    public const PNG = "\x89PNG\r\n\x1a\n\0\0\0\x0DIHDR\0\0\0\x40\0\0\0\x30\x08\x06\0\0\0fake";

    public function __construct(public string $png = self::PNG, public ?EngineFailedException $failure = null, public bool $available = true)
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
