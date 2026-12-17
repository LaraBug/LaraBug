<?php

namespace LaraBug\Support;

use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Contracts\Cache\Repository as CacheRepository;

/**
 * The cache LaraBug keeps its own entries in: the sleep marker of every
 * reported exception and the CVE trigger's last sent hash.
 *
 * Laravel's file cache only deletes an expired entry when the same key is
 * read again, so the marker of an exception that never comes back stays on
 * disk for good. On that driver LaraBug's entries live in a directory of their
 * own, larabug inside the cache directory, where StoragePruner can remove them
 * without touching the application's own cache files. Every other driver
 * expires entries by itself and is used as it is.
 */
class SdkCache
{
    public static function repository(): CacheRepository
    {
        $default = Cache::store();

        $directory = static::directory();

        if ($directory === null) {
            return $default;
        }

        $permission = config('cache.stores.'.config('cache.default').'.permission');

        return new Repository(new FileStore($default->getStore()->getFilesystem(), $directory, $permission));
    }

    /**
     * Where LaraBug's entries live, or null when the default cache store does
     * not keep its entries in files.
     */
    public static function directory(): ?string
    {
        $store = Cache::store()->getStore();

        if (! $store instanceof FileStore) {
            return null;
        }

        return static::directoryIn($store->getDirectory());
    }

    public static function directoryIn(string $cacheDirectory): string
    {
        return rtrim($cacheDirectory, '/\\').DIRECTORY_SEPARATOR.'larabug';
    }
}
