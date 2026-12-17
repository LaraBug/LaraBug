# Changelog

All notable changes to `larabug` will be documented in this file

## Unreleased

- Delete the sleep markers LaraBug leaves in the file cache. Laravel's file cache only deletes an expired entry when the same key is read again, so the marker of every exception that did not come back stayed in `storage/framework/cache/data` for good. LaraBug's cache entries now live in one directory, `larabug` inside the cache directory, which is pruned of expired entries and kept within 1,000 entries and 1 MB. On other cache drivers nothing changes.
- The CVE trigger's last sent hash and back off move into that directory too, so they are removed once CVE scanning is turned off.
- Leftovers of earlier 3.x versions (sleep markers in both key formats, and the CVE trigger's keys) are found among the application's cache files and deleted automatically, at most once a month, and by `php artisan larabug:prune`. `--dry-run` lists them without deleting anything.
- A cache that cannot be written to, such as one on a read-only filesystem, no longer turns a report that was delivered into a failed one.
- The README says what LaraBug keeps on disk, for how long, and how to turn it off.

## 3.8.4

- Send an `X-LaraBug-Sdk` header with every report, naming the SDK, PHP and Laravel versions (`larabug-php/3.8.4 php/8.1.2 laravel/9.52.0`). The SDK version comes from Composer 2's `InstalledVersions`, then from `vendor/composer/installed.json` on Composer 1, and is `unknown` when neither has it. The `User-Agent` stays `LaraBug-Package`.

## 1.3.1 - 2019-10-11

- Cleanups & L6
