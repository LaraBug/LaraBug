<?php

namespace LaraBug\Tests\Mocks;

use RuntimeException;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Cache\LockProvider;

/**
 * A cache store that remembers nothing and records every write, so a test can
 * prove LaraBug never stores anything in the application's cache. By default
 * a write also throws, which LaraBug has to survive without storing anything.
 */
class SpyCacheStore implements Store, LockProvider
{
    /** @var array */
    public static $writes = [];

    /** @var bool */
    public static $throw = true;

    public function get($key)
    {
        return null;
    }

    public function many(array $keys)
    {
        return array_fill_keys($keys, null);
    }

    public function put($key, $value, $seconds)
    {
        return $this->write('put', $key);
    }

    public function putMany(array $values, $seconds)
    {
        foreach (array_keys($values) as $key) {
            $this->write('putMany', $key);
        }

        return true;
    }

    public function increment($key, $value = 1)
    {
        $this->write('increment', $key);

        return 1;
    }

    public function decrement($key, $value = 1)
    {
        $this->write('decrement', $key);

        return 0;
    }

    public function forever($key, $value)
    {
        return $this->write('forever', $key);
    }

    public function touch($key, $seconds)
    {
        return $this->write('touch', $key);
    }

    public function forget($key)
    {
        return $this->write('forget', $key);
    }

    public function flush()
    {
        return $this->write('flush', '*');
    }

    public function getPrefix()
    {
        return '';
    }

    public function lock($name, $seconds = 0, $owner = null)
    {
        $this->write('lock', $name);
    }

    public function restoreLock($name, $owner)
    {
        $this->write('restoreLock', $name);
    }

    protected function write(string $method, string $key): bool
    {
        static::$writes[] = $method.' '.$key;

        if (static::$throw) {
            throw new RuntimeException("Cache {$method} of {$key}");
        }

        return true;
    }
}
