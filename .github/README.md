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

## Filtering reports

To change an exception report before it is sent, or to drop it, register a filter once, in the `boot` method of a service provider. It receives the report and the throwable, and returns the report to send, or `null` to send nothing:

```php
use Throwable;
use LaraBug\LaraBug;

LaraBug::filterReportsUsing(function (array $report, Throwable $exception) {
    if ($exception instanceof PaymentDeclined) {
        return null;
    }

    $report['exception'] = preg_replace('/\b\d{13,19}\b/', '[card]', $report['exception']);

    return $report;
});
```

A filter that throws sends nothing, so a filter written to remove something never lets it through by failing. Pass `null` to remove the filter.

The request's credentials never need a filter: the headers listed in `requests.redact_headers` and the session and `remember_*` cookies are sent as `***`.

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

## SDK version

Every request the SDK sends carries an `X-LaraBug-Sdk` header naming the SDK, PHP and Laravel versions, for example `larabug-php/4.0.2 php/8.4.27 laravel/13.42.0`. The SDK version is read from Composer and is `unknown` when Composer does not list the package. An event flushed from the retry buffer carries the version that sent it, not the one that kept it.

## Documentation

Full documentation (configuration, exception capturing, queue and job monitoring, user context, testing, and troubleshooting) lives at **[larabug.com/docs](https://www.larabug.com/docs)**.

## Related

- [LaraBug JavaScript SDK](https://github.com/LaraBug/larabug-js). Frontend error tracking for vanilla JavaScript, React, Vue 3, and Inertia.js.
- [LaraBug Mobile](https://github.com/LaraBug/larabug-mobile). The iOS and Android app.

## License

The LaraBug Laravel SDK is open source software licensed under the [MIT license](http://opensource.org/licenses/MIT).
