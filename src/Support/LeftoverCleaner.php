<?php

namespace LaraBug\Support;

use Generator;
use Throwable;

/**
 * Deletes what earlier 3.x versions left in the application's file cache.
 *
 * Those versions kept a sleep marker for every reported exception and the CVE
 * trigger's keys in the application's cache. Laravel's file cache only deletes
 * an expired entry when the same key is read again, which for those never
 * happens any more, so they stay on disk for good. LaraBug keeps nothing in
 * the application now. This only deletes files it can prove are LaraBug's, and
 * never throws.
 */
class LeftoverCleaner
{
    /**
     * The CVE trigger's keys (3.8.0 to 3.8.4).
     *
     * @var string[]
     */
    protected static array $cveKeys = [
        'larabug.cve.last_sent_hash',
        'larabug.cve.last_sent_at',
        'larabug.cve.backoff_until',
    ];

    /**
     * @return string[] The files deleted, or in a dry run the files that would be.
     */
    public function clean(bool $dryRun = false): array
    {
        $found = [];

        try {
            foreach ($this->cacheDirectories() as $directory) {
                foreach ($this->entries($directory) as $path) {
                    if ($this->isLeftover($path)) {
                        $found[] = $path;
                    }
                }
            }
        } catch (Throwable $exception) {
            // Whatever was found so far still goes.
        }

        if ($dryRun) {
            return $found;
        }

        // Another process may have got there first. The directories these
        // empty stay, since the application may be about to write into one of
        // them and its write would fail if it were gone.
        return array_values(array_filter($found, function ($path) {
            return @unlink($path);
        }));
    }

    protected function isLeftover(string $path): bool
    {
        $hash = basename($path);

        return in_array($hash, array_map('sha1', static::$cveKeys), true)
            || $this->isSleepMarker($path, $hash);
    }

    /**
     * A sleep marker's value is its own key, larabug. followed by a slug of the
     * exception (3.0 to 3.8.1) or an md5 of it (3.8.2 to 3.8.4), and the file
     * cache names the file after the sha1 of that key. Both have to match, so
     * no entry of the application's is ever taken for one.
     */
    protected function isSleepMarker(string $path, string $hash): bool
    {
        $size = @filesize($path);
        $largestMarker = 1048576;

        if ($size === false || $size > $largestMarker) {
            return false;
        }

        $head = @file_get_contents($path, false, null, 0, 32);

        if (! is_string($head) || ! preg_match('/^\d{10}s:\d+:"larabug\./', $head)) {
            return false;
        }

        $contents = @file_get_contents($path);

        if (! is_string($contents)) {
            return false;
        }

        $value = @unserialize(substr($contents, 10), ['allowed_classes' => false]);

        return is_string($value) && strpos($value, 'larabug.') === 0 && sha1($value) === $hash;
    }

    /**
     * Every file store in the cache config, since earlier versions wrote to
     * whichever was the default. Read from the config alone, so no cache
     * store is resolved or connected to.
     *
     * @return string[]
     */
    protected function cacheDirectories(): array
    {
        $directories = [];

        foreach ((array) config('cache.stores', []) as $store) {
            if (! is_array($store) || ($store['driver'] ?? null) !== 'file' || ! is_string($store['path'] ?? null)) {
                continue;
            }

            if (! is_dir($store['path'])) {
                continue;
            }

            $real = realpath($store['path']);

            $directories[$real === false ? $store['path'] : $real] = $store['path'];
        }

        return array_values($directories);
    }

    /**
     * The entries of a file cache directory, which Laravel keeps at
     * aa/bb/aabb... after the sha1 of their key.
     */
    protected function entries(string $directory): Generator
    {
        foreach ($this->children($directory, '/^[0-9a-f]{2}$/') as $first) {
            foreach ($this->children($first, '/^[0-9a-f]{2}$/') as $second) {
                foreach ($this->children($second, '/^[0-9a-f]{40}$/') as $path) {
                    if (is_file($path)) {
                        yield $path;
                    }
                }
            }
        }
    }

    protected function children(string $directory, string $pattern): array
    {
        $names = is_dir($directory) ? @scandir($directory) : false;

        $children = [];

        foreach ($names ?: [] as $name) {
            if (preg_match($pattern, $name)) {
                $children[] = $directory.DIRECTORY_SEPARATOR.$name;
            }
        }

        return $children;
    }
}
