<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Scanner;

use Nowo\DocumentExtractKitBundle\Domain\Port\MalwareScannerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ScanVerdict;

use function fclose;
use function feof;
use function fopen;
use function fread;
use function fwrite;
use function is_resource;
use function pack;
use function parse_url;
use function str_ends_with;
use function str_starts_with;
use function stream_set_timeout;
use function stream_socket_client;
use function strlen;
use function trim;

/**
 * Scans through a ClamAV daemon (`clamd`) with `INSTREAM` over a Unix or TCP socket (`scanner.clamd.dsn`, env-only:
 * `unix:///run/clamav/clamd.sock` or `tcp://clamav:3310`), with a connect and a read timeout. Anything but an
 * explicit `OK` is not clean: a `FOUND` answer is infected, every other outcome (timeout, size limit, broken socket)
 * is an error, so intake fails closed. A DSN that is not allowed ({@see self::allows()}) is such an error too: nothing
 * is connected to, and the DSN is not printed.
 */
final readonly class ClamdScanner implements MalwareScannerInterface
{
    /** Chunk size sent per INSTREAM frame. */
    public const CHUNK = 65536;

    /**
     * Connection settings.
     */
    public function __construct(private string $dsn, private float $connectTimeout = 5.0, private int $readTimeout = 60)
    {
    }

    /**
     * The DSN rule: `unix://` or `tcp://`, with a port up to 65535. Checked at build time for a literal, on every scan
     * always (an environment variable is only known then).
     */
    public static function allows(string $dsn): bool
    {
        return str_starts_with($dsn, 'unix://') || (str_starts_with($dsn, 'tcp://') && parse_url($dsn) !== false);
    }

    /**
     * {@inheritDoc}
     */
    public function scan(string $path): ScanVerdict
    {
        if (!self::allows($this->dsn)) {
            return ScanVerdict::Error;
        }
        $file = @fopen($path, 'r');
        if (!is_resource($file)) {
            return ScanVerdict::Error;
        }
        $socket = @stream_socket_client($this->dsn, $errno, $error, $this->connectTimeout);
        if (!is_resource($socket)) {
            fclose($file);

            return ScanVerdict::Error;
        }
        stream_set_timeout($socket, $this->readTimeout);
        try {
            // The command goes out with the first chunk (or the terminator of an empty file).
            $command = "zINSTREAM\0";
            while (!feof($file)) {
                $chunk = (string) fread($file, self::CHUNK);
                if ($chunk !== '' && @fwrite($socket, $command . pack('N', strlen($chunk)) . $chunk) === false) {
                    return ScanVerdict::Error;
                }
                $command = $chunk === '' ? $command : '';
            }
            @fwrite($socket, $command . pack('N', 0));
            $answer = '';
            while (!feof($socket)) {
                $read = fread($socket, 4096);
                if ($read === false || $read === '') {
                    break;
                }
                $answer .= $read;
            }
        } finally {
            fclose($file);
            fclose($socket);
        }
        $answer = trim($answer, "\0\r\n ");

        return match (true) {
            str_ends_with($answer, ': OK')   => ScanVerdict::Clean,
            str_ends_with($answer, ' FOUND') => ScanVerdict::Infected,
            default                          => ScanVerdict::Error,
        };
    }
}
