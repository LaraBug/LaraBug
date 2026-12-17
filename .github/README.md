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

## Nothing kept in your application

The SDK keeps nothing in your application: no files on disk, nothing in the system's temporary directory, and no entries in your cache, whatever the driver. Everything it needs to remember lives in the memory of the PHP process, capped in size, and goes when the process ends. Under PHP-FPM that is the end of each request. In a queue worker or under Octane it lasts as long as the worker.

What that means in practice:

- **An outage.** When the LaraBug server answers with a 5xx or cannot be reached, a batch of logs or queue jobs is retried within the process (`LB_LOGS_MAX_RETRIES` and `LB_MAX_RETRIES`, 3 attempts by default) and then dropped. Exceptions and the other telemetry are sent once. Nothing is kept to send later, so what is reported during an outage is lost.
- **A server in trouble.** A send holds its worker until the server has answered. After a send that got no answer, or one that took 2 seconds or longer (`LB_SLOW_ANSWER`, 0 to switch it off), the process sends nothing for 30 seconds, and after a 5xx with a `Retry-After` header for as long as it asks, up to 10 minutes. Under PHP-FPM that holds for the rest of the request only.
- **Limits.** A 402 or 429 from the server holds that stream back for the window it asks for, in memory, as before.
- **Repeats.** The first occurrence of an exception is sent at once. Repeats of it within `larabug.sleep` (60 seconds) in the same process are counted rather than sent, and the count goes out as `repeats` on the next report of that exception, or at the end of the request, the job or the process. Under PHP-FPM a request rolls up its own repeats, a queue worker or an Octane worker rolls them up across jobs and requests. The EXPLAIN interval (`LB_QUERY_EXPLAIN_INTERVAL`) holds per process, and a deprecation is counted per process and sent with its count. Across processes, the server groups what arrives.
- **Sampling.** `LB_EXCEPTIONS_SAMPLE_RATE` (between 0 and 1, default 1) sends that share of the exceptions Laravel's exception handler reports, and each report sent below 1 carries its `sample_rate`, so LaraBug can count what was left out. An exception you report yourself with `LaraBug::handle()` is always sent.
- **CVE scans** need no scheduler and no stored state. With `LB_CVE_TRIGGER=request` (the default), the lockfiles are sent after every `composer install` or `composer update` (which runs `package:discover`; without keys or a network it does nothing and never fails the install), and whenever the LaraBug server asks for them in an answer, which it does once it has had none from the project for a day. Those go after the request or the job, never while the request is served. `both`, the default before 4.4.1 and still the value in a config published back then, now means the same as `request`.
- **Queue depth** needs no scheduler either. Every send says the application may be asked for a sample, and the LaraBug server asks for one at most once a minute per project, in its answer. The process it asked measures its queues after its request or job (or when it ends) and sends the sample, so there is one sample a minute however many servers you run. A queue whose workers have stopped is still measured as long as anything else of the application reports. `LB_QUEUE_DEPTH=false` stops the server asking. `php artisan larabug:queue-depth` sends a sample by hand.
- **Your schedule.** The package adds nothing to it, and `php artisan schedule:list` shows no LaraBug task, whatever a published `config/larabug.php` says. To also scan the lockfiles from the scheduler (an application without traffic, say), set `LB_CVE_SCHEDULED=true` next to the request trigger, or `LB_CVE_TRIGGER=schedule` for the schedule alone. `LB_CVE_SCHEDULE` sets its cadence (`daily` by default). It runs on every server, without `onOneServer` or `withoutOverlapping`, whose mutexes live in your cache.
- **The JavaScript report endpoint** is limited by the LaraBug server. To also put Laravel's throttle in front of it, which keeps its counters in your cache, set `LB_REPORT_THROTTLE=60,1`.

Earlier versions did keep things: a retry buffer and two small state files in `storage/larabug`, and entries in your cache. They are removed after the next `composer install` or `composer update` (which runs `package:discover`), and by hand with the command below. During a zero downtime deploy the old release keeps serving after the new one has cleaned up, and can write `storage/larabug` again before the switch. So the first time a process is about to send something, it checks once whether `storage/larabug` is there and, if it is, runs the same cleanup.

```
php artisan larabug:prune --dry-run   # list what would be removed
php artisan larabug:prune
```

That removes `storage/larabug` with everything in it, the files the retry buffer named in an `LB_RETRY_BUFFER_PATH` that pointed elsewhere (and nothing else there), and those cache entries that are provably LaraBug's: the CVE check's entries, whose file names are known, and the exception sleep markers, whose value is their own key and whose file is named after that key's sha1. Other entries earlier versions put in the cache (EXPLAIN claims, deprecation counters) cannot be told apart from your own, so they are left to expire. With the `file` driver, Laravel removes an expired entry when it is read again, and `php artisan cache:clear` removes them all.

The retry buffer settings (`LB_RETRY_BUFFER_ENABLED`, `LB_RETRY_BUFFER_PATH`, `LB_RETRY_BUFFER_MAX_EVENTS`, `LB_RETRY_BUFFER_MAX_BYTES`, `LB_RETRY_BUFFER_MAX_AGE`, `LB_RETRY_BUFFER_SCHEDULE`) are deprecated: accepted and ignored, apart from the path the cleanup looks in. `LB_RETRY_BUFFER_SLOW_ANSWER` still works and is now `LB_SLOW_ANSWER`. `LB_LOG_DEPRECATIONS_CACHE_STORE` and `LB_CVE_REQUEST_THROTTLE_HOURS` are deprecated the same way. `php artisan larabug:flush` still runs, as `larabug:prune`.

## Compression

Bodies of 1 KB or more are sent gzip compressed, compressed in memory. A batch of telemetry shrinks to about a tenth of its size. A self hosted server from before compression cannot read them: the body it refused is sent once more as it is, and that process sends it nothing compressed afterwards. Under PHP-FPM that is one extra request per web request, so switch compression off for such a server. Without the zlib extension nothing is compressed.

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
