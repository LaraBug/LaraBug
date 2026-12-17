# Changelog

All notable changes to `larabug` will be documented in this file

## 3.9.0 - 2026-12-17

- LaraBug keeps nothing in the application any more: no files and no cache entries. On the file cache driver Laravel only deletes an expired entry when the same key is read again, so the sleep marker of every exception that did not come back stayed in `storage/framework/cache/data` for good.
- Reported exceptions are remembered in memory for `sleep` seconds, up to the last 1,000, for the life of the PHP process. Under Octane and in queue workers that spans requests and jobs. Under PHP-FPM it only holds back a repeat within the same request.
- The CVE request trigger no longer keeps the last sent hash in the cache. With `request` or `both`, `composer.lock` is now sent after `package:discover` (every `composer install` and `composer update`), and once per process when LaraBug's response to a report carries `X-LaraBug-Lockfile-Wanted: composer`, which it sends when it has had no lockfile from the project for a day. On a web request that send waits until the response is out. Both use a five second timeout and are skipped without keys. `cve.request_throttle_hours` no longer does anything.
- The scheduled CVE scan (`schedule` and `both`) no longer uses `withoutOverlapping()` or `onOneServer()`, which keep their mutex in the cache.
- What earlier 3.x versions left in the file cache (sleep markers in both key formats, and the CVE scan's keys) is deleted after `package:discover`, so after every `composer install` and `composer update`, and by `php artisan larabug:prune`. `--dry-run` lists the files without deleting them. Only files that are provably LaraBug's go.
- Require `guzzlehttp/guzzle` `^7.19.1`. Guzzle 6 is end of life, and every Guzzle 7 release before 7.19.1 has a known advisory. 7.19.1 still runs on PHP 7.2.5 and up.

## 3.8.4

- Send an `X-LaraBug-Sdk` header with every report, naming the SDK, PHP and Laravel versions (`larabug-php/3.8.4 php/8.1.2 laravel/9.52.0`). The SDK version comes from Composer 2's `InstalledVersions`, then from `vendor/composer/installed.json` on Composer 1, and is `unknown` when neither has it. The `User-Agent` stays `LaraBug-Package`.

## 1.3.1 - 2019-10-11

- Cleanups & L6
