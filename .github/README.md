<a href="https://www.larabug.com" target="_blank"><img width="150" src="assets/logo.png" alt="LaraBug"></a>

# LaraBug Laravel SDK

Official Laravel SDK for [larabug.com](https://www.larabug.com). Captures unhandled exceptions and queued job failures from Laravel 6 through 13 on PHP 7.4 and newer.

[![Software License](https://poser.pugx.org/larabug/larabug/license.svg)](../LICENSE.md)
[![Latest Version on Packagist](https://poser.pugx.org/larabug/larabug/v/stable.svg)](https://packagist.org/packages/larabug/larabug)
[![Build Status](https://github.com/LaraBug/LaraBug/actions/workflows/run-tests.yml/badge.svg?branch=master)](https://github.com/LaraBug/LaraBug/actions/workflows/run-tests.yml?query=branch%3Amaster)
[![Total Downloads](https://poser.pugx.org/larabug/larabug/d/total.svg)](https://packagist.org/packages/larabug/larabug)

## Installation

```bash
composer require larabug/larabug
```

Publish the config file:

```bash
php artisan vendor:publish --provider="LaraBug\ServiceProvider"
```

Set your credentials in `.env`:

```
LB_KEY=your-login-key
LB_PROJECT_KEY=your-project-key
```

Get both keys from your project at [larabug.com](https://www.larabug.com).

Finally, add `larabug` to your default log stack in `config/logging.php`:

```php
'channels' => [
    'stack' => [
        'driver' => 'stack',
        'channels' => ['single', 'larabug'],
        'ignore_exceptions' => false,
    ],

    'larabug' => [
        'driver' => 'larabug',
    ],
],
```

That's it. Every unhandled exception, and every failed queue job, now reports to LaraBug automatically.

## Upgrading to 3.9.1

LaraBug no longer adds `larabug:scan` to your schedule, also when you published `config/larabug.php` and it still says `both`. `both` now works the same as `request`, the new default: `composer.lock` is sent after every `composer install` and `composer update`, and when LaraBug asks for it. Nothing to change for that. To keep the daily scan alongside, set `LB_CVE_SCHEDULED=true` in `.env`. `php artisan schedule:list` shows whether it is on.

## What LaraBug keeps in your application

LaraBug writes no files and keeps no entries of its own in your application's cache.

* It remembers the exceptions it reported for `sleep` seconds (60 by default) in memory, up to the last 1,000, so a repeat is not sent again. That memory lasts as long as the PHP process. Under Octane or in a queue worker that covers every request or job the process handles. Under PHP-FPM every request starts empty, so only a repeat within the same request is held back. Set `'sleep' => 0` in `config/larabug.php` to turn it off.
* The CVE scan needs no stored state either. With `LB_CVE_TRIGGER` set to `request` (the default) or `both` (the same since 3.9.1), `composer.lock` is sent after every `composer install` and `composer update` (when Composer runs `package:discover`), and once more whenever LaraBug answers a report saying it has had none from the project for a day. On a web request that send waits until the response is out. Each send has a five second timeout, never fails the install, and is skipped without keys. `php artisan larabug:scan` sends it by hand.
* LaraBug adds nothing to your application's schedule unless you ask for it. With `LB_CVE_SCHEDULED=true`, or `LB_CVE_TRIGGER` set to `schedule`, the scheduler (`schedule:run`) runs `larabug:scan` too (daily, or as `LB_CVE_SCHEDULE` says), without an overlap or one server lock, since both live in the cache.
* The one entry in your cache comes from Laravel itself: the JavaScript report route (`/larabug-api/javascript-report`) is rate limited with Laravel's `throttle` middleware, which counts requests per client in the cache.

Versions up to 3.8.4 kept a sleep marker for every reported exception, and the CVE scan's last sent hash, in your application's cache. On the file cache driver those stayed in `storage/framework/cache/data` for good, since Laravel only deletes an expired file when the same key is read again. They are deleted after every `composer install` and `composer update` (when Composer runs `package:discover`).

A zero-downtime deploy leaves a gap: the old release keeps serving for a while after the new one cleaned up, and when it runs 3.8.4 or older it can write those entries again. So the first time a process sends something to LaraBug, it looks for them once in the default cache store (only on the file driver, after the response on a web request) and deletes them. That is remembered in memory, so under PHP-FPM it happens once per request that sends something, and under Octane or in a queue worker once per worker.

To see or delete them yourself:

```bash
php artisan larabug:prune --dry-run
php artisan larabug:prune
```

Only files that are provably LaraBug's go: a sleep marker's content has to be its own key, and its file name the sha1 of that key. Your application's own cache entries are never touched.

## Documentation

Full documentation — configuration, exception capturing, queue and job monitoring, user context, testing, and troubleshooting — lives at **[larabug.com/docs](https://www.larabug.com/docs)**.

## Related

- [LaraBug JavaScript SDK](https://github.com/LaraBug/larabug-js) — frontend error tracking for Vanilla JavaScript, React, Vue 3, and Inertia.js.

## License

The LaraBug Laravel SDK is open source software licensed under the [MIT license](http://opensource.org/licenses/MIT).
