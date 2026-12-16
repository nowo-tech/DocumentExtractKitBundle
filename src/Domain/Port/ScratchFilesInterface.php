<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use RuntimeException;

/**
 * Private temporary copies of source files for the engines (mode 0600 in the bundle's work directory).
 */
interface ScratchFilesInterface
{
    /**
     * Copies a stream to a new private file and returns its path (the stream is not closed).
     *
     * @param resource $stream
     *
     * @throws RuntimeException when the copy cannot be written
     */
    public function fromStream($stream): string;

    /**
     * Removes a copy made by {@see self::fromStream()}; a missing file is not an error.
     */
    public function remove(string $path): void;
}
