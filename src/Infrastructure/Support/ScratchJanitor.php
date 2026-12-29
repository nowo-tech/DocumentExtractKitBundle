<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Support;

use function array_keys;
use function glob;
use function is_dir;
use function is_file;
use function is_link;
use function register_shutdown_function;
use function rmdir;
use function unlink;

/**
 * Removes the private directories of {@see TempFiles} that a fatal error (memory exhausted, a killed worker) left
 * behind: every live directory is tracked until it is removed, and one shutdown function, registered once per
 * process, removes whatever is still tracked. The list only holds directories in use, so it stays empty between
 * documents in a long-running worker (FrankenPHP, Messenger).
 */
final class ScratchJanitor
{
    // @igor-ignore - process-wide list of live temporary directories, emptied as each one is removed (bounded, no request data)
    /** @var array<string, true> directories created and not removed yet */
    private static array $live = []; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty

    // @igor-ignore - set once per process when the shutdown cleanup is registered
    private static bool $registered = false; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty

    /**
     * Tracks a directory just created.
     */
    public static function track(string $dir): void
    {
        if (!self::$registered) {
            // A dying worker (fatal error) still runs it: that is the only case it has anything left to remove.
            // @igor-ignore - one handler per process on purpose: it only removes the directories still tracked when the process dies
            register_shutdown_function(self::cleanup(...)); // @phpstan-ignore frankenphp.worker.noRegisterShutdownFunction
            // @igor-ignore - set once per process, the handler above is never registered twice
            self::$registered = true; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty
        }
        // @igor-ignore - a live temporary directory, removed from the list by purge() when its run ends (no request data kept)
        self::$live[$dir] = true; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty
    }

    /**
     * Removes a directory and the regular files in it (links are removed, never followed), and stops tracking it.
     */
    public static function purge(string $dir): void
    {
        // @igor-ignore - removal half of the push in track() (ignored there): callers purge in a finally, so the list is bounded to the running document
        unset(self::$live[$dir]);
        if (is_link($dir) || !is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $entry) {
            if (is_link($entry) || is_file($entry)) {
                @unlink($entry);
            }
        }
        @rmdir($dir);
    }

    /**
     * Removes every tracked directory (the shutdown function).
     */
    public static function cleanup(): void
    {
        foreach (array_keys(self::$live) as $dir) {
            self::purge($dir);
        }
    }

    /**
     * Whether a directory is tracked.
     */
    public static function tracks(string $dir): bool
    {
        return isset(self::$live[$dir]);
    }
}
