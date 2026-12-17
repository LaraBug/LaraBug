<a href="https://www.larabug.com" target="_blank"><img width="150" src="assets/logo.png" alt="LaraBug"></a>

# LaraBug Laravel SDK

Official Laravel SDK for [larabug.com](https://www.larabug.com). Captures unhandled exceptions and queued job failures from Laravel 11, 12 and 13 on PHP 8.2 and newer.

[![Software License](https://img.shields.io/packagist/l/larabug/larabug)](https://github.com/LaraBug/LaraBug/blob/master/LICENSE)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/larabug/larabug)](https://packagist.org/packages/larabug/larabug)
[![Tests](https://img.shields.io/github/checks-status/LaraBug/LaraBug/master?label=tests)](https://github.com/LaraBug/LaraBug/commits/master)
[![Total Downloads](https://img.shields.io/packagist/dt/larabug/larabug)](https://packagist.org/packages/larabug/larabug)

## Installation

```bash
composer require larabug/larabug
```

The package works with Guzzle 7 and Guzzle 8, so it installs on a new Laravel 13 application as is. Laravel 10 and older, or PHP 8.1 and older, need the 3.x line (`composer require larabug/larabug:^3.0`).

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

## Grouping exceptions into issues

Most applications never need this, because LaraBug groups an exception by where it happens and what it says. Every report also carries the exception's code when it has one, so a database deadlock and a missing table thrown from the same line become two issues (the code of a database exception is its SQLSTATE).

A fingerprint is for when that grouping is wrong for you: one failure that LaraBug splits over many issues because its message changes, or several failures it puts in one issue that you want apart. Every exception with the same fingerprint lands in the same issue, wherever it was thrown and whatever it says. A fingerprint is cut to 190 characters.

An exception class can name its own fingerprint by implementing `Fingerprintable`. Returning `null` hands the decision to the callback below, or to the usual grouping when there is none:

```php
use LaraBug\Concerns\Fingerprintable;

class PaymentGatewayTimeout extends RuntimeException implements Fingerprintable
{
    public function larabugFingerprint(): ?string
    {
        return 'payment-gateway-timeout';
    }
}
```

For exceptions you do not own, register a callback once, in the `boot` method of a service provider. It receives the throwable and returns a fingerprint, or `null` for the usual grouping:

```php
use Throwable;
use LaraBug\LaraBug;
use Illuminate\Http\Client\ConnectionException;

LaraBug::fingerprintUsing(fn (Throwable $exception) => $exception instanceof ConnectionException
    ? 'http-connection-failed'
    : null);
```

An exception's own fingerprint wins over the callback. A callback or a `larabugFingerprint()` that throws never stops the report: the exception is then sent without a fingerprint.

## Retry buffer

When the LaraBug server answers with a 5xx or cannot be reached (a deploy, maintenance mode, an outage), the SDK keeps what it was sending on local disk instead of dropping it. Kept events go out again, oldest first, on the next send that succeeds and from `php artisan larabug:flush`. The package schedules that command every minute while something is waiting, so it only needs `schedule:run`. A flush holds a lock, so two processes never send the same event, and it stops at the first server error. A `Retry-After` header on a 5xx is honoured for up to 10 minutes, and a server that cannot be reached holds sends for 30 seconds, so only the first request pays the timeout.

A send holds its worker until the server has answered, so a slow server is treated like one that cannot be reached: an answer that takes 2 seconds or longer (`LB_RETRY_BUFFER_SLOW_ANSWER`, 0 to switch it off) also holds sends for 30 seconds. When that time is up, one process finds out whether the server is back while the others keep their events in the buffer, so a server in trouble costs one worker at a time and never the whole pool.

A 4xx is never kept, since it will not get better. A 429 or 402 is handled by the backoff as before. CVE scans and queue depth samples are never kept either. Only the payload that would have been sent is written, after the data filters ran, and never your login key. Nothing the buffer does can throw into your application: if it cannot write, the event is lost as it was before.

```
LB_RETRY_BUFFER_ENABLED=true
LB_RETRY_BUFFER_PATH=/path/on/local/disk
LB_RETRY_BUFFER_MAX_EVENTS=500
LB_RETRY_BUFFER_MAX_BYTES=5242880
LB_RETRY_BUFFER_MAX_AGE=86400
LB_RETRY_BUFFER_SLOW_ANSWER=2
```

The path defaults to `storage/larabug/retry-buffer` and the age is in seconds. Past the age bound an event is dropped. Past the count or size bound the oldest telemetry goes first, and exceptions only once no telemetry is left. Every server keeps its own buffer, so the path has to be writable by both the web server and the user the scheduler runs as.

## Compression

Bodies of 1 KB or more are sent gzip compressed once the LaraBug server has said it reads gzip, which it does with an `Accept-Encoding: gzip` header on its answers. A batch of telemetry shrinks to about a tenth of its size. A self hosted server that does not say so is sent every body as it is, and a compressed body the server could not read is sent once more uncompressed. What the server said is remembered in `storage/larabug/accepts-gzip`. Without the zlib extension nothing is compressed.

```
LB_COMPRESS=true
LB_COMPRESS_THRESHOLD=1024
```

## What the SDK keeps on disk

The SDK writes to one directory, `storage/larabug`, and nowhere else. It never writes to the system's temporary directory, and it never writes a compressed payload: bodies are gzip compressed in memory.

| Path | What it is | How long it stays |
| --- | --- | --- |
| `retry-buffer/*.json` | One event the server could not take, as plain JSON | Until it is sent, and at most `LB_RETRY_BUFFER_MAX_AGE` seconds (a day by default). Never more than `LB_RETRY_BUFFER_MAX_EVENTS` files or `LB_RETRY_BUFFER_MAX_BYTES` bytes |
| `retry-buffer/*.tmp` | An event being written, renamed to `.json` once it is complete | An hour, when the process writing it was stopped halfway |
| `retry-buffer/.retry-after` | Until when sending is paused after an outage | Until the server answers again, or an hour after the pause ran out |
| `retry-buffer/.lock` | Keeps two processes from sending the same event | Until nothing is waiting and no flush is running |
| `accepts-gzip` | The server URL, once that server has said it reads gzip | While it is true. Removed when compression is switched off or the server changes |
| `cve-settled` | When the lockfiles last looked unchanged, so they are not hashed after every request | While it holds, at most `LB_CVE_REQUEST_THROTTLE_HOURS`. Removed when the request trigger is switched off |

On a server that reaches LaraBug, that leaves `accepts-gzip` and `cve-settled`, a few hundred bytes. The retry buffer directory only appears during an outage and goes again afterwards. Nothing is buffered without a login key and a project key, so a laptop or a CI job without a key writes nothing there.

`php artisan larabug:flush --prune` removes what is no longer needed: events past the bounds, a buffer that was switched off or moved with `LB_RETRY_BUFFER_PATH`, state that ran out, and temporary files of writes that never finished. The package schedules it daily on every server (it needs `schedule:run`), and runs it after every `composer install` or `composer update`, so files an earlier version left behind go with the upgrade. It only ever removes files named the way the SDK names them, so a buffer pointed at a directory of your own leaves your files alone.

```
php artisan larabug:flush --prune --dry-run   # list what would be removed
php artisan larabug:flush --prune --all       # remove everything the SDK keeps, unsent events included
```

The daily prune is added to your schedule, so it shows up in `schedule:list`. To keep the package out of your schedule, or out of your deploys, switch either off and run the command yourself when you want to:

```
LB_PRUNE_SCHEDULE=false      # no daily larabug:flush --prune in your schedule
LB_PRUNE_ON_UPGRADE=false    # no prune after composer install or update
```

With the daily prune off, the retry buffer still stays within its bounds, since every write and every flush trims it. What goes stale without the prune is small: the lock, a pause long run out, a buffer you switched off or moved, and state files that no longer hold.

To keep nothing on disk at all, switch off the retry buffer (`LB_RETRY_BUFFER_ENABLED=false`), compression (`LB_COMPRESS=false`) and the request trigger of the CVE check (`LB_CVE_TRIGGER=schedule`), then run `php artisan larabug:flush --prune --all` once. Every write is best effort: on a read only filesystem the SDK keeps working and keeps nothing.

The SDK also puts a few short lived entries in your application's cache: the `sleep` window per exception, the EXPLAIN interval per query, the deprecation counters and the CVE check's last sent hashes. With the `file` cache driver, Laravel only deletes an expired entry when it is read again, so those stay in `storage/framework/cache` like any other expired entry of your application.

## SDK version

Every request the SDK sends carries an `X-LaraBug-Sdk` header naming the SDK, PHP and Laravel versions, for example `larabug-php/4.0.2 php/8.4.27 laravel/13.42.0`. The SDK version is read from Composer and is `unknown` when Composer does not list the package. An event flushed from the retry buffer carries the version that sent it, not the one that kept it.

## Documentation

Full documentation (configuration, exception capturing, queue and job monitoring, user context, testing, and troubleshooting) lives at **[larabug.com/docs](https://www.larabug.com/docs)**.

## Related

- [LaraBug JavaScript SDK](https://github.com/LaraBug/larabug-js). Frontend error tracking for vanilla JavaScript, React, Vue 3, and Inertia.js.
- [LaraBug Mobile](https://github.com/LaraBug/larabug-mobile). The iOS and Android app.

## License

The LaraBug Laravel SDK is open source software licensed under the [MIT license](http://opensource.org/licenses/MIT).
