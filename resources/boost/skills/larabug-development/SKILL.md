---
name: larabug-development
description: Use when configuring the LaraBug package, controlling what it reports, or sending data to LaraBug from application code. Covers config/larabug.php and the LB_* environment variables, filtering sensitive data, manual exception reporting, per-exception context, queue job tracking, trace propagation between applications, Livewire component tracking, log shipping, CVE scanning, the JavaScript client, and testing with the LaraBug fake.
metadata:
  author: LaraBug
  tags:
    - error-tracking
    - monitoring
    - observability
    - larabug
---

# LaraBug Development

## When to use this skill

Use it when working on anything the `larabug/larabug` package does: configuring it, deciding what it reports, filtering what leaves the application, reporting from code, or writing tests around it.

To investigate an error that LaraBug has already recorded, use the `larabug-issue-triage` skill instead.

## Configuration

Everything lives in `config/larabug.php`, published with:

```
php artisan vendor:publish --provider="LaraBug\ServiceProvider"
```

Credentials come from either a DSN or a pair of keys. The DSN wins when both are set. Without either, the package collects nothing and sends nothing, which is what a local checkout or a CI run without the keys gets.

```
LB_DSN=https://login-key:project-key@www.larabug.com/api/log

# or
LB_KEY=your-login-key
LB_PROJECT_KEY=your-project-key
```

Read the config file before changing behaviour. Every key documents what it does and what it costs, and the answer to "how do I make it report X" is almost always a key that already exists.

### Reporting is scoped to environments

`larabug.environments` defaults to `['production']`. Nothing is sent from any other environment, which is the usual reason a developer reports that "LaraBug is not working" locally. Add the environment deliberately rather than removing the check, and remember an empty array disables reporting everywhere.

### What is on by default

| Feature | Default | Switch |
|---|---|---|
| Exceptions | on | `larabug.register_exception_handler` |
| Queue jobs | on | `LB_TRACK_JOBS` |
| Queue depth | follows queue jobs | `LB_QUEUE_DEPTH`, sampled when the server asks, nothing scheduled |
| Livewire components | on | `LB_TRACK_LIVEWIRE` |
| CVE scanning | on | `LB_CVE_ENABLED` |
| npm lockfile in CVE scans | on | `LB_CVE_NPM` |
| Logs | on, from `info` up | `LB_LOGS_ENABLED`, `LB_LOGS_LEVEL` |
| Deprecations | follows logs | `LB_LOG_DEPRECATIONS` |
| HTTP requests | on, sampled at a tenth | `LB_TRACK_REQUESTS`, `LB_REQUEST_SAMPLE_RATE` |
| Artisan commands | on | `LB_TRACK_COMMANDS` |
| Scheduled tasks | on | `LB_TRACK_SCHEDULED_TASKS` |
| Queries, cache calls and outgoing HTTP calls of a command or scheduled task | on | `LB_TRACK_RUN_QUERIES` |
| Query plans for slow SELECTs | off | `LB_QUERY_EXPLAIN` |

Every stream is collected out of the box, so an installation never looks healthy while silently reporting errors only. Each one still spends the account's event quota, so reach for its sample rate or level before switching it off, and never raise a sample rate or switch on query plans unless you were asked to.

## Exceptions

The package registers itself with the exception handler while `larabug.register_exception_handler` is true, so an application does not wire anything up. If you set it to `false` to gain per-exception control, report by hand:

```php
use LaraBug\Facade as LaraBug;

try {
    $this->chargeCustomer($order);
} catch (PaymentFailed $exception) {
    LaraBug::handle($exception);

    throw $exception;
}
```

Never do both. An application that keeps the handler registered and also calls `handle()` reports every exception twice and bills for both.

### Adding context

Context set before an exception is reported travels with it. It is cleared per capture, when an Octane request starts and when a queue worker starts the next job:

```php
use LaraBug\LaraBug;

LaraBug::context(['order_id' => $order->id, 'gateway' => 'mollie']);
```

### Grouping into issues

LaraBug groups an exception by where it is thrown and what it says, and sends its code (a database exception's SQLSTATE) so a deadlock and a missing table on one line stay apart. Only reach for a fingerprint when that grouping is wrong for the application. Every exception with the same fingerprint lands in one issue, and it is cut to 190 characters. An exception class can implement `LaraBug\Concerns\Fingerprintable`, and a callback covers exceptions the application does not own. The exception's own answer wins, and either one returning `null` leaves the usual grouping:

```php
use Throwable;
use LaraBug\LaraBug;
use Illuminate\Http\Client\ConnectionException;

LaraBug::fingerprintUsing(fn (Throwable $exception) => $exception instanceof ConnectionException
    ? 'http-connection-failed'
    : null);
```

### Changing or dropping a report

A filter registered once, in a service provider's `boot`, sees every exception report before it is sent. It returns the report to send, or `null` to send nothing. A filter that throws sends nothing:

```php
use Throwable;
use LaraBug\LaraBug;

LaraBug::filterReportsUsing(fn (array $report, Throwable $exception) => $exception instanceof PaymentDeclined ? null : $report);
```

### Suppressing noise

- `larabug.except` lists exception classes that are never sent. `NotFoundHttpException` is there by default.
- `larabug.sleep` (seconds) rolls up repeats of the same exception within the process: the first is sent at once, the rest are counted and sent as one report with `repeats`, so a hot loop in a worker reports once a minute rather than ten thousand times. It is kept in memory, never in the cache, so under PHP-FPM it holds per request.
- `LB_EXCEPTIONS_SAMPLE_RATE` (0 to 1, default 1) samples what Laravel's exception handler reports. `LaraBug::handle()` is never sampled, so report an exception that must always arrive yourself. Do not lower it unless you were asked to.

### Identifying the user

An authenticated user is attached automatically, and left out when resolving it fails. A model is sent via `toArray()`, which usually sends more than you want. Implement the interface to choose:

```php
use LaraBug\Concerns\Larabugable;

class User extends Authenticatable implements Larabugable
{
    public function toLarabug(): array
    {
        return ['id' => $this->id, 'plan' => $this->plan];
    }
}
```

## Keeping sensitive data out

`larabug.blacklist` holds glob patterns matched against parameter keys, and it already covers passwords, tokens, authorization, card details, names and emails. Add to it rather than replacing it when the application has its own sensitive fields.

An exception report never carries the request's credentials: the headers in `requests.redact_headers` and the session and `remember_*` cookies are sent as `***`.

Request monitoring has its own, separate controls, and the cautious defaults are deliberate:

- `capture_headers` is on, but `redact_headers` replaces `authorization`, `cookie` and friends with a marker.
- `capture_payload_on_error` is off, and even when on it only keeps the body of a failed request. `redact_fields` masks keys inside it.
- `capture_mail_recipients` is off. Query strings are never recorded at all, since reset tokens and signed URL signatures live there.
- Cache keys are always templated to their shape before they leave the process, so an id, a uuid or a session id inside a key never is. There is no opt-out, because the key is also the rollup key on the panel and a literal one widens that rollup per value.

Do not switch these on to make debugging easier without saying out loud what starts being stored.

Livewire has two of its own, both on, both filtered by `larabug.blacklist` before anything is kept: `livewire.capture_parameters` (the arguments a component method was called with) and `livewire.capture_updates` (the values properties were changed to). Switch either off to keep the method or property name and drop what came with it.

## Queue jobs

Job tracking is on by default and reports failures at full rate regardless of `jobs.sample_rate`. Every job is tracked; the `Trackable` traits, `->track()` and `dispatch_tracked()` are deprecated and change nothing, so do not add them.

Filter volume with `jobs.only_queues`, `jobs.ignore_queues` and `jobs.ignore_jobs` before reaching for `sample_rate`.

A queue whose workers have stopped sends no job records at all, so queue depth is measured as well (`jobs.depth`): the LaraBug server asks for a sample at most once a minute per project in its answer to anything the application sends, and the process it asked measures after its request or job. Nothing is added to the schedule. It measures the default connection's queue and every queue Horizon supervises in the current environment. Set `jobs.depth.queues` to a list of `connection:queue` strings, such as `['redis:default', 'redis:emails']`, to measure exactly those instead.

## Tracing across applications

Every request, job, command and scheduled task has a trace id. A queued job names the trace that dispatched it as its parent, and a request that arrives with a W3C `traceparent` header names the caller's trace as its parent, which is how one story is followed from one monitored application into another. The receiving application only reads that header with request monitoring on (`LB_TRACK_REQUESTS`).

For that header to go out, list the hosts of your own applications in `requests.trace_propagation_targets`:

```
LB_TRACE_PROPAGATION_TARGETS=api.example.com,*.internal.example.com
```

The list is empty by default, which sends the header nowhere. Keep it that way for third parties: a payment provider or a webhook receiver has no use for your trace id. `*.example.com` matches any host below example.com but not example.com itself, so list both when both are wanted. Hosts are compared case insensitively and without the port, and nothing is read as a regular expression. A `traceparent` the call already sets is kept.

Only calls made through Laravel's `Http` client get the header. Guzzle used directly, outside the `Http` facade, is out of reach, so set the header yourself there with `LaraBug\Requests\Traceparent::forCurrentTrace()` when the other end is yours.

## Livewire

On by default, and free in an application that does not have Livewire installed: nothing loads a Livewire class or runs unless the container has one.

It exists because a Livewire update is otherwise unreadable. Every component in the application posts to the same endpoint, so the route says nothing, and the body is a snapshot blob that no exception can be read against. An exception thrown in a component therefore carries the component it happened in, the method the client asked it to run, that method's arguments and the properties the client changed.

Arguments arrive from the browser as a positional list, which nothing can filter. They are named from the component method's own signature first, so `save($reference, $password)` is scrubbed as `password` rather than slipping through as an anonymous string. Component state itself is never collected, only the updates.

Component lifecycle timings (mount, hydrate, update, call, render, dehydrate) land on the request timeline beside queries and cache calls, so they also need `LB_TRACK_REQUESTS`. The request record carries names only and never a component value.

```
LB_TRACK_LIVEWIRE=false
LB_LIVEWIRE_CAPTURE_PARAMETERS=false
LB_LIVEWIRE_CAPTURE_UPDATES=false
```

## Query plans

A slow query on a request record does not say why it was slow. With `LB_QUERY_EXPLAIN=true`, LaraBug asks the database for the plan of a slow SELECT and attaches a summary to that query: whether it scans a whole table, which table, the planner's row estimate, and the index it used or could have used. That is how the panel tells a missing index apart from a query that is merely slow.

It is off by default because it runs a statement of LaraBug's own against the application's database. What runs is plain `EXPLAIN` on MySQL and MariaDB, and `EXPLAIN (FORMAT JSON)` on Postgres, with the original bindings on the same connection. Never `EXPLAIN ANALYZE`, so the query itself is not executed again. Other drivers are never explained.

Only a query already kept on a sampled request is considered, and only when it is a single read only SELECT (no `FOR UPDATE`, no write inside a CTE) that took at least `queries.explain.min_duration_ms` (100 by default). Each statement is explained at most once per `queries.explain.interval` seconds (3600 by default) per process, tracked in memory (under PHP-FPM, per request). Queries inside `DB::pretend()` are skipped.

The EXPLAIN runs after the response has been sent, so it never delays the query or the response, and a failing one is swallowed. MariaDB caps it at one second. MySQL and Postgres run it uncapped, since neither can cap a single statement safely outside a transaction. The bindings are only used to run it: neither they nor the raw plan are sent.

```
LB_QUERY_EXPLAIN=true
LB_QUERY_EXPLAIN_MIN_DURATION_MS=100
LB_QUERY_EXPLAIN_INTERVAL=3600
```

Switch it on only when asked, and say what it runs.

## Logs

On by default. The package defines a `larabug-logs` channel and adds it to the application's default channel itself: appended to it when that is a stack, or wrapped together with it in a new `larabug-stack` when it is a single channel. The application keeps logging exactly where it did before. Naming the channel in the stack yourself is fine, it is never added twice.

```
LB_LOGS_LEVEL=info
LB_LOGS_ENABLED=false
```

Logs run at far higher volume than exceptions and count against the plan, so `debug` from production is rarely what anyone wants. `LB_LOGS_ENABLED=false` stops shipping without touching the logging config. Defining your own channel called `larabug-logs` overrides the package's.

### Deprecations

Laravel writes PHP and Laravel deprecations to a channel of their own (`LOG_DEPRECATIONS_CHANNEL`), which discards them unless the application names one. The package points that channel at LaraBug. If the application already sends deprecations somewhere, that destination keeps them and LaraBug is stacked next to it. `LOG_DEPRECATIONS_TRACE` works as it does in Laravel.

A deprecation fires on every call, so each process sends it at most once an hour, with the number of occurrences it stands for. The count is kept in memory, never in the cache, so under PHP-FPM a request sends its own record. They travel with the other log lines as warnings on the `deprecations` channel and count against the same allowance. They are on whenever logs are:

```
LB_LOG_DEPRECATIONS=false
LB_LOG_DEPRECATIONS_INTERVAL=3600
LB_LOG_DEPRECATIONS_CACHE_STORE=redis
```

## CVE scanning

Scans `composer.lock` and the JavaScript lockfile against LaraBug's database and raises findings as issues. Only package names, versions and a hash of each lock file leave the application.

The JavaScript lockfile is the first of `package-lock.json`, `pnpm-lock.yaml` and `yarn.lock` in the application's root. `pnpm-lock.yaml` is only read when `symfony/yaml` is installed; do not add it just for this unless you were asked to. `LB_CVE_NPM=false` scans `composer.lock` alone.

`LB_CVE_ENABLED` alone does not start scanning: the project also has to have CVE scanning enabled in LaraBug. Until it does, the server answers 403, so leaving it on is close to free. With `LB_CVE_TRIGGER=request` (the default) the lockfiles are sent after every `composer install` or `composer update` and whenever the server asks for them in an answer, and nothing is scheduled. `both` means the same since 4.4.1. `LB_CVE_SCHEDULED=true` also schedules `larabug:scan`, and `schedule` uses that alone. Do not schedule it unless you were asked to. Nothing about it is stored in the application.

## JavaScript errors

Include the client in a layout to report browser errors to the same project:

```blade
@larabugJavaScriptClient
```

The client posts to `/larabug-api/javascript-report`, which every visitor can reach, so the route is rate limited per IP address (`LB_REPORT_THROTTLE`, 60 a minute by default). A browser error reports the message, the stack, the file and the line the browser gave it. No source is read from the server for these: the file a browser names is a URL on the visitor's machine, not a path here.

## Artisan commands

- `php artisan larabug:test` sends a deliberate exception to verify credentials and connectivity. Reach for this first when reporting appears broken.
- `php artisan larabug:scan` runs a CVE scan now.
- `php artisan larabug:prune` removes what earlier versions of the package left in the application (`--dry-run` lists it). The package itself keeps nothing on disk or in the cache.
- `php artisan larabug:queue-depth --show` prints the queue depth samples instead of sending them.

## Testing

Swap in the fake and assert against it. Never assert by pointing tests at the real API.

```php
use LaraBug\Facade as LaraBug;

LaraBug::fake();

$this->post('/orders', $payload)->assertStatus(500);

LaraBug::assertSent(PaymentFailed::class);
```

Available assertions: `assertSent()`, `assertNotSent()`, `assertNothingSent()` and `assertRequestsSent(int $count)`. `assertSent()` and `assertNotSent()` accept an optional callback for asserting against the reported payload.
