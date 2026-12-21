<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Symfony\Component\Process\Process;

use function file;
use function file_put_contents;
use function json_decode;
use function str_contains;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;

use const FILE_IGNORE_NEW_LINES;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * A running `tests/Fixtures/bin/model-api.php`: its address and the complete requests it received.
 */
final class ModelApi
{
    public readonly string $port;

    private readonly Process $process;

    private readonly string $log;

    /**
     * @param string $behaviours comma-separated, see the script
     */
    public function __construct(string $behaviours)
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'dxapi');
        file_put_contents($this->log, '');
        $this->process = new Process([PHP_BINARY, __DIR__ . '/../Fixtures/bin/model-api.php', $this->log, $behaviours], null, null, null, 120.0);
        $this->process->start();
        $this->process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));
        $this->port = trim($this->process->getOutput());
    }

    public function url(): string
    {
        return 'http://127.0.0.1:' . $this->port;
    }

    /**
     * The complete requests received so far.
     *
     * @return list<array{connection: int, path: string, body: int}>
     */
    public function requests(): array
    {
        $requests = [];
        foreach (file($this->log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            /** @var array{connection: int, path: string, body: int} $request */
            $request    = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
            $requests[] = $request;
        }

        return $requests;
    }

    /**
     * Stops the server: its port then refuses connections.
     */
    public function stop(): void
    {
        $this->process->stop(0);
        @unlink($this->log);
    }
}
