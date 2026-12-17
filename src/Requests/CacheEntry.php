<?php

declare(strict_types=1);

namespace LaraBug\Requests;

/**
 * The shape of one cache entry, whichever execution it lands on.
 *
 * Building one templates the key, which is the expensive part of a cache
 * event and happens inside the application's own work. So it is only built
 * for an event that will be kept.
 */
class CacheEntry
{
    /**
     * The key as its shape rather than its instance, and the ttl only where
     * it means something, which is on a write.
     *
     * The key used to be kept up to its first colon, which lost the shape of
     * every key it did collapse (`user:8213:profile` became `user`) and
     * collapsed nothing at all in a key with no colon, which is exactly what a
     * session id, a rate limiter key and a scheduled task key are. Those went
     * to the rollup one row per value.
     *
     * @see CacheKeyTemplate for what collapses and why it holds no regex.
     *
     * @return array{
     *     op: string,
     *     key_prefix: string,
     *     store: string,
     *     ttl: int
     * }
     */
    public static function from(string $op, object $event): array
    {
        return [
            'op' => $op,
            'key_prefix' => CacheKeyTemplate::template((string) ($event->key ?? '')),
            'store' => (string) ($event->storeName ?? ''),
            'ttl' => $op === 'write' ? (int) ($event->seconds ?? 0) : 0,
        ];
    }
}
