<?php

namespace LaraBug\Support;

use Generator;
use Throwable;

/**
 * What earlier versions of the package left in the application, found and
 * removed. The package itself keeps nothing in the application anymore: no
 * files, no cache entries.
 *
 * Three places, and in each only what is provably the package's:
 *
 *   storage/larabug          everything in it: the retry buffer, accepts-gzip
 *                            and cve-settled of 4.0 to 4.3
 *   LB_RETRY_BUFFER_PATH     when it pointed elsewhere, only the files named
 *                            the way the retry buffer named them
 *   the file cache stores    the CVE check's entries, whose keys are fixed so
 *                            their file names are known, and the exception
 *                            sleep markers, whose value is their own key and
 *                            whose file is named after that key's sha1
 *
 * Other entries the package wrote to the cache (EXPLAIN claims, deprecation
 * counters) carry a hash of something this process cannot know, so nothing
 * proves they are the package's, and they are left alone. Every one of them
 * expires, and Laravel removes it the next time it is read.
 *
 * Runs after package:discover, which composer runs on every install and
 * update, from `larabug:prune`, and before the first send of a process that
 * finds storage/larabug back. Never throws.
 */
class Leftovers
{
    protected static bool $lookedForStorageDirectory = false;

    /** @var array<int, string> The cache keys of the CVE check, the same from 3.8 to 4.3. */
    protected static array $cveCacheKeys = [
        'larabug.cve.last_sent_hash',
        'larabug.cve.last_sent_npm_hash',
        'larabug.cve.last_sent_at',
        'larabug.cve.backoff_until',
        'larabug.cve.trigger_lock',
    ];

    /** @var array<int, string> The names the retry buffer gave its files. */
    protected static array $retryBufferFiles = [
        '/^\d{10}\.\d{6}-[0-9a-f]{8}(-(issues|telemetry))?\.(json|tmp)$/',
        '/^\.retry-after(\.[0-9a-f]{8}\.tmp)?$/',
        '/^\.lock$/',
    ];

    /**
     * @return array<string, string> Path => what it was.
     */
    public static function prune(bool $dryRun = false): array
    {
        try {
            return [
                ...static::storageDirectory($dryRun),
                ...static::movedRetryBuffer($dryRun),
                ...static::cacheEntries($dryRun),
            ];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * During a zero downtime deploy, package:discover prunes in the new
     * release while the old one keeps serving, and can write storage/larabug
     * again before the switch. Nothing would remove that until the next
     * composer install, so the first send of every process looks for the
     * directory once, and cleans up when it is back. One is_dir per process
     * otherwise, remembered in memory.
     */
    public static function pruneOnceIfLeftBehind(): void
    {
        if (static::$lookedForStorageDirectory) {
            return;
        }

        static::$lookedForStorageDirectory = true;

        try {
            if (! @is_dir(storage_path('larabug'))) {
                return;
            }
        } catch (Throwable) {
            return;
        }

        static::prune();
    }

    /**
     * @internal For tests, which share one process and its static state.
     */
    public static function forgetTheLook(): void
    {
        static::$lookedForStorageDirectory = false;
    }

    /**
     * @return array<string, string>
     */
    protected static function storageDirectory(bool $dryRun): array
    {
        $directory = storage_path('larabug');

        if (! is_dir($directory)) {
            return [];
        }

        $removed = [];

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            $path = $file->getPathname();

            if ($file->isDir()) {
                static::removeDirectory($path, $dryRun);

                continue;
            }

            static::remove($path, 'file of an earlier version, in storage/larabug', $dryRun, $removed);
        }

        static::removeDirectory($directory, $dryRun);

        return $removed;
    }

    /**
     * @return array<string, string>
     */
    protected static function movedRetryBuffer(bool $dryRun): array
    {
        $directory = rtrim((string) config('larabug.retry_buffer.path', ''), '/\\');

        if ($directory === '' || ! is_dir($directory)) {
            return [];
        }

        $removed = [];

        foreach (@scandir($directory) ?: [] as $name) {
            foreach (static::$retryBufferFiles as $pattern) {
                if (preg_match($pattern, $name)) {
                    static::remove("{$directory}/{$name}", 'retry buffer file of an earlier version, in LB_RETRY_BUFFER_PATH', $dryRun, $removed);

                    break;
                }
            }
        }

        static::removeDirectory($directory, $dryRun);

        return $removed;
    }

    /**
     * The application may be about to write into a directory this empties,
     * so the file cache's directories stay.
     *
     * @return array<string, string>
     */
    protected static function cacheEntries(bool $dryRun): array
    {
        $removed = [];
        $cveFiles = array_flip(array_map('sha1', static::$cveCacheKeys));

        foreach (static::fileCacheDirectories() as $directory) {
            foreach (static::entries($directory) as $path) {
                $hash = basename($path);

                if (isset($cveFiles[$hash])) {
                    static::remove($path, 'cache entry of the CVE check of an earlier version', $dryRun, $removed);

                    continue;
                }

                if (static::isSleepMarker($path, $hash)) {
                    static::remove($path, 'exception sleep marker of an earlier version', $dryRun, $removed);
                }
            }
        }

        return $removed;
    }

    /**
     * A sleep marker's value is its own key: larabug. followed by a slug of
     * the exception (3.0 to 3.8.1) or an md5 of it (3.8.2 on). The file cache
     * names the file after the sha1 of the key. Both have to match, so no
     * entry of the application's is ever taken for one.
     */
    protected static function isSleepMarker(string $path, string $hash): bool
    {
        $size = @filesize($path);

        if ($size === false || $size > 4096) {
            return false;
        }

        $contents = @file_get_contents($path);

        if (! is_string($contents) || ! preg_match('/^\d{10}s:\d+:"larabug\./', $contents)) {
            return false;
        }

        $value = @unserialize(substr($contents, 10), ['allowed_classes' => false]);

        return is_string($value) && str_starts_with($value, 'larabug.') && sha1($value) === $hash;
    }

    /**
     * Every file store's directory, since earlier versions wrote to the
     * default store and, for deprecations, to any store they were given.
     *
     * @return array<int, string>
     */
    protected static function fileCacheDirectories(): array
    {
        $directories = [];

        foreach ((array) config('cache.stores', []) as $store) {
            if (is_array($store) && ($store['driver'] ?? null) === 'file' && is_string($store['path'] ?? null)) {
                $directories[realpath($store['path']) ?: rtrim($store['path'], '/\\')] = true;
            }
        }

        return array_keys($directories);
    }

    /**
     * The entries of a file cache directory, which Laravel keeps at
     * aa/bb/aabb... after the sha1 of their key. Nothing else in it is looked
     * at.
     *
     * @return Generator<int, string>
     */
    protected static function entries(string $directory): Generator
    {
        foreach (static::children($directory, '/^[0-9a-f]{2}$/') as $first) {
            foreach (static::children($first, '/^[0-9a-f]{2}$/') as $second) {
                $prefix = basename($first).basename($second);

                foreach (static::children($second, "/^{$prefix}[0-9a-f]{36}$/") as $path) {
                    yield $path;
                }
            }
        }
    }

    /**
     * @return array<int, string>
     */
    protected static function children(string $directory, string $pattern): array
    {
        $children = [];

        foreach ((is_dir($directory) ? @scandir($directory) : false) ?: [] as $name) {
            if (preg_match($pattern, $name)) {
                $children[] = "{$directory}/{$name}";
            }
        }

        return $children;
    }

    /**
     * Only once it is empty, which rmdir() checks.
     */
    protected static function removeDirectory(string $directory, bool $dryRun): void
    {
        if ($dryRun) {
            return;
        }

        @rmdir($directory);
    }

    /**
     * @param  array<string, string>  $removed
     */
    protected static function remove(string $path, string $what, bool $dryRun, array &$removed): void
    {
        if (! $dryRun && ! @unlink($path) && file_exists($path)) {
            return;
        }

        $removed[$path] = $what;
    }
}
