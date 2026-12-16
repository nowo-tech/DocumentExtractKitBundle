<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Support;

use Nowo\DocumentExtractKitBundle\Domain\Port\ScratchFilesInterface;
use RuntimeException;

use function bin2hex;
use function chmod;
use function clearstatcache;
use function dirname;
use function fclose;
use function filemtime;
use function fileowner;
use function fileperms;
use function fopen;
use function fstat;
use function fwrite;
use function glob;
use function is_dir;
use function is_link;
use function is_string;
use function mkdir;
use function preg_match;
use function random_bytes;
use function rtrim;
use function str_starts_with;
use function stream_copy_to_stream;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function time;
use function tmpfile;

/**
 * Private temporary files for the engines. Every engine call and every source copy gets a fresh directory created
 * with mode 0700 under a random name (`nowo-dx-…`, `nowo-dxs-…`), so nothing is ever written into a directory another
 * user can read or pre-create; files are created exclusively (`x`) with mode 0600 before a byte is written. Without a
 * configured work directory these private directories live directly in the system temporary directory (which must be
 * sticky or not writable by others). A configured work directory is created 0700 when missing and refused when it
 * is not owned by the process user or gives any right to group or others. Never shared between requests.
 *
 * A run that dies before its cleanup (a fatal error) leaves nothing behind: {@see ScratchJanitor} removes the live
 * directories at shutdown, and {@see self::sweep()} removes directories older than `$staleAfter` seconds.
 */
final readonly class TempFiles implements ScratchFilesInterface
{
    /** Name prefix of a per-call directory. */
    private const CALL = 'nowo-dx-';

    /** Name prefix of the directory of a source copy. */
    private const COPY = 'nowo-dxs-';

    /**
     * @param string|null $baseDir the bundle's work directory (`engines.work_dir`); null: the system temporary
     *                             directory holds the per-call private directories
     * @param int $staleAfter age in seconds after which {@see self::sweep()} removes a directory (longer than any run)
     */
    public function __construct(private ?string $baseDir = null, private int $staleAfter = 7200)
    {
    }

    /**
     * Runs `$work` with a fresh private directory holding `$bytes` as `input.<extension>`; removes it afterwards.
     *
     * @template T
     *
     * @param callable(string $file, string $dir): T $work
     *
     * @throws RuntimeException when the directory or the file cannot be written
     *
     * @return T
     */
    public function with(string $bytes, string $extension, callable $work): mixed
    {
        $dir = $this->privateDir(self::CALL);
        try {
            $file = $dir . '/input.' . $extension;
            $this->write($file, $bytes, 'The temporary file cannot be written.');

            return $work($file, $dir);
        } finally {
            ScratchJanitor::purge($dir);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function fromStream($stream): string
    {
        $dir  = $this->privateDir(self::COPY);
        $path = $dir . '/source';
        try {
            $this->write($path, $stream, 'The temporary copy cannot be written.');
        } catch (RuntimeException $e) {
            ScratchJanitor::purge($dir);

            throw $e;
        }

        return $path;
    }

    /**
     * {@inheritDoc}
     */
    public function remove(string $path): void
    {
        $prefix = $this->parent() . '/' . self::COPY;
        if (!str_starts_with($path, $prefix) || preg_match('#\A[0-9a-f]{16}/source\z#D', substr($path, strlen($prefix))) !== 1) {
            return;
        }
        ScratchJanitor::purge(dirname($path));
    }

    /**
     * {@inheritDoc}
     */
    public function sweep(): void
    {
        $before = time() - $this->staleAfter;
        $owner  = self::processOwner();
        foreach ([self::CALL, self::COPY] as $prefix) {
            foreach (glob($this->parent() . '/' . $prefix . '*') ?: [] as $dir) {
                // Only our own private directories: our name, a real directory (not a link), owned by the process
                // user and still 0700, and older than any run.
                clearstatcache(true, $dir);
                if (preg_match('#/' . $prefix . '[0-9a-f]{16}\z#D', $dir) === 1 && !is_link($dir) && is_dir($dir)
                    && @fileowner($dir) === $owner && ((int) @fileperms($dir) & 0777) === 0700 && (int) @filemtime($dir) < $before) {
                    ScratchJanitor::purge($dir);
                }
            }
        }
    }

    /**
     * The user id files created by this process get (from a throwaway file), or -1 when none can be created.
     */
    private static function processOwner(): int
    {
        $probe = @tmpfile() ?: null;
        $uid   = $probe === null ? -1 : (fstat($probe) ?: ['uid' => -1])['uid'];
        if ($probe !== null) {
            fclose($probe);
        }

        return $uid;
    }

    /**
     * Creates a fresh 0700 directory under the parent and checks the parent is private.
     *
     * @throws RuntimeException
     */
    private function privateDir(string $prefix): string
    {
        $parent = $this->parent();
        if (is_string($this->baseDir) && !is_dir($parent) && !@mkdir($parent, 0700, true) && !is_dir($parent)) {
            throw new RuntimeException('The work directory cannot be created.');
        }
        $dir = $parent . '/' . $prefix . bin2hex(random_bytes(8));
        if (!@mkdir($dir, 0700)) {
            throw new RuntimeException('The temporary directory cannot be created.');
        }
        ScratchJanitor::track($dir);
        clearstatcache(true, $parent);
        $mode = (int) @fileperms($parent);
        // A configured directory: ours and closed to group and others. The system one: sticky, or not writable by others.
        $open = is_string($this->baseDir) ? ($mode & 0077) !== 0 || @fileowner($parent) !== @fileowner($dir) : ($mode & 0022) !== 0 && ($mode & 01000) === 0;
        if ($open) {
            ScratchJanitor::purge($dir);

            throw new RuntimeException('The work directory is not private.');
        }

        return $dir;
    }

    /**
     * Creates `$path` exclusively, restricts it to 0600 and only then writes the bytes or copies the stream.
     *
     * @param resource|string $source
     *
     * @throws RuntimeException
     */
    private function write(string $path, mixed $source, string $failure): void
    {
        $out     = @fopen($path, 'x');
        $written = $out !== false && @chmod($path, 0600) && (is_string($source) ? @fwrite($out, $source) : @stream_copy_to_stream($source, $out)) !== false;
        if ($out !== false) {
            fclose($out);
        }
        if (!$written) {
            throw new RuntimeException($failure);
        }
    }

    /**
     * The directory the private directories are created in.
     */
    private function parent(): string
    {
        return is_string($this->baseDir) ? rtrim($this->baseDir, '/') : rtrim(sys_get_temp_dir(), '/');
    }
}
