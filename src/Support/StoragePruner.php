<?php

namespace LaraBug\Support;

use Generator;
use Throwable;
use Illuminate\Support\Carbon;

/**
 * Removes the files LaraBug leaves in the file cache.
 *
 * Laravel's file cache deletes an expired entry only when the same key is read
 * again, which for the sleep marker of a one off exception never happens. This
 * deletes LaraBug's expired entries, keeps its directory within a number of
 * files and bytes, and clears what earlier 3.x versions left among the
 * application's own cache files. It never throws and never deletes a file it
 * cannot tell is LaraBug's.
 */
class StoragePruner
{
    protected static int $maxFiles = 1000;

    protected static int $maxBytes = 1048576;

    /** Seconds between two prunes of LaraBug's own directory. */
    protected static int $pruneInterval = 60;

    /** Seconds between two searches for what earlier versions left behind. */
    protected static int $legacyInterval = 2592000;

    protected static string $prunedKey = 'larabug.storage.pruned_at';

    protected static string $legacyPrunedKey = 'larabug.storage.legacy_pruned_at';

    /**
     * The CVE trigger kept these in the application's cache directory until
     * they moved into LaraBug's own.
     *
     * @var string[]
     */
    protected static array $movedKeys = [
        'larabug.cve.last_sent_hash',
        'larabug.cve.last_sent_at',
        'larabug.cve.backoff_until',
    ];

    /**
     * Runs after every request and command, and prunes on one in a hundred,
     * so the others never touch the disk for this.
     */
    public function pruneAfterTermination(): void
    {
        if (! $this->winsLottery()) {
            return;
        }

        $this->pruneIfDue();
    }

    public function pruneIfDue(): void
    {
        try {
            $cache = SdkCache::repository();

            if ($cache->get(static::$prunedKey)) {
                return;
            }

            $cache->put(static::$prunedKey, 1, static::$pruneInterval);

            $legacy = ! $cache->get(static::$legacyPrunedKey);

            $this->prune(false, $legacy);

            if ($legacy) {
                $cache->put(static::$legacyPrunedKey, 1, static::$legacyInterval);
            }
        } catch (Throwable $exception) {
            // A cache that cannot be written to has nothing of LaraBug's to prune.
        }
    }

    /**
     * @return string[] The files deleted, or in a dry run the files that would be.
     */
    public function prune(bool $dryRun = false, bool $legacy = true): array
    {
        $active = SdkCache::directory();

        $deleted = $active === null ? [] : $this->pruneOwnDirectory($active, $dryRun);

        if (! $legacy) {
            return $deleted;
        }

        foreach ($this->cacheDirectories($active) as $directory) {
            $deleted = array_merge($deleted, $this->pruneLegacy($directory, $active, $dryRun));
        }

        return $deleted;
    }

    /**
     * Expired entries go, then the oldest until the directory is within its
     * number of files and bytes.
     */
    protected function pruneOwnDirectory(string $directory, bool $dryRun): array
    {
        $now = Carbon::now()->getTimestamp();

        $bookkeeping = array_map('sha1', array_merge([static::$prunedKey, static::$legacyPrunedKey], static::$movedKeys));

        $deleted = [];
        $kept = [];

        foreach ($this->entries($directory) as $path) {
            $expiration = @file_get_contents($path, false, null, 0, 10);
            $modified = (int) @filemtime($path);

            $expired = is_string($expiration) && preg_match('/^\d{10}$/', $expiration)
                ? $now >= (int) $expiration
                // Unreadable is what Laravel treats as expired too. A file this
                // young may still be being written, so it gets a minute.
                : $modified < time() - 60;

            if ($expired) {
                $deleted[] = $path;

                continue;
            }

            if (! in_array(basename($path), $bookkeeping, true)) {
                $kept[] = [$path, $modified, (int) @filesize($path)];
            }
        }

        usort($kept, function (array $a, array $b) {
            return $b[1] <=> $a[1];
        });

        $files = 0;
        $bytes = 0;

        foreach ($kept as $entry) {
            $files++;
            $bytes += $entry[2];

            if ($files > static::$maxFiles || $bytes > static::$maxBytes) {
                $deleted[] = $entry[0];
            }
        }

        return $this->delete($deleted, $dryRun, true);
    }

    /**
     * What earlier 3.x versions left among the application's own cache files:
     * sleep markers in both key formats they used and the CVE trigger's keys.
     * Also empties a directory of LaraBug's own that is no longer in use,
     * because the application moved to another cache driver or path.
     */
    protected function pruneLegacy(string $directory, ?string $active, bool $dryRun): array
    {
        $moved = array_map('sha1', static::$movedKeys);

        $leftovers = [];

        foreach ($this->entries($directory) as $path) {
            $hash = basename($path);

            if (in_array($hash, $moved, true) || $this->isSleepMarker($path, $hash)) {
                $leftovers[] = $path;
            }
        }

        // The application may be about to write into a directory this empties,
        // and its write would fail if the directory were gone, so those stay.
        $deleted = $this->delete($leftovers, $dryRun, false);

        $own = SdkCache::directoryIn($directory);

        if ($active !== null && $this->normalize($own) === $this->normalize($active)) {
            return $deleted;
        }

        $deleted = array_merge($deleted, $this->delete(iterator_to_array($this->entries($own), false), $dryRun, true));

        if (! $dryRun && is_dir($own)) {
            @rmdir($own);
        }

        return $deleted;
    }

    /**
     * A sleep marker's value is its own key, larabug. followed by a slug of the
     * exception (3.0 to 3.8.1) or an md5 of it (3.8.2 on), and the file cache
     * names the file after the sha1 of that key. Both have to match, so no
     * other entry is ever taken for one.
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
     * @param string[] $paths
     * @return string[]
     */
    protected function delete(array $paths, bool $dryRun, bool $removeEmptiedDirectories): array
    {
        if ($dryRun) {
            return $paths;
        }

        $deleted = [];
        $parents = [];

        foreach ($paths as $path) {
            // Another process may have got there first.
            if (@unlink($path)) {
                $deleted[] = $path;
            }

            $parents[dirname($path)] = true;
        }

        if (! $removeEmptiedDirectories) {
            return $deleted;
        }

        // The file cache nests every entry two directories deep. Left behind
        // empty, those directories add up to tens of thousands. rmdir() fails
        // on one that is not empty, which is the check.
        foreach (array_keys($parents) as $parent) {
            if (@rmdir($parent)) {
                @rmdir(dirname($parent));
            }
        }

        return $deleted;
    }

    /**
     * Every file store's directory in the cache config, and the default
     * store's, since earlier versions wrote to whichever was the default.
     *
     * @return string[]
     */
    protected function cacheDirectories(?string $active): array
    {
        $directories = [];

        foreach ((array) config('cache.stores', []) as $store) {
            if (is_array($store) && ($store['driver'] ?? null) === 'file' && is_string($store['path'] ?? null)) {
                $directories[] = $store['path'];
            }
        }

        if ($active !== null) {
            $directories[] = dirname($active);
        }

        $unique = [];

        foreach ($directories as $directory) {
            $unique[$this->normalize($directory)] = $directory;
        }

        return array_values($unique);
    }

    /**
     * The entries of a file cache directory, which Laravel keeps at
     * aa/bb/aabb... after the sha1 of their key. Anything else in it, such as
     * LaraBug's own directory inside the application's, is left alone.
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

    protected function normalize(string $directory): string
    {
        $real = realpath($directory);

        return rtrim($real === false ? $directory : $real, '/\\');
    }

    protected function winsLottery(): bool
    {
        return random_int(1, 100) === 1;
    }
}
