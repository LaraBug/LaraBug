# LaraBug SDK review against Nightwatch, Sentry and Flare

This compares the LaraBug Laravel SDK (4.x, as of 4.3.0) with three other Laravel SDKs, area by area, and ranks what is worth taking from them. It was written alongside the branch that implements the first part of that list.

The packages read were `laravel/nightwatch`, `getsentry/sentry-laravel` with `getsentry/sentry-php` (the 5.0 development line of the core), and `spatie/laravel-flare` with `spatie/flare-client-php` (the v3 rewrite). All five are MIT licensed, like this package. They were read for their designs only. No code was copied, and nothing below should be read as a reason to copy any.

Each area ends with a verdict for every idea in it:

* **Keep**: what we do is as good as or better than the alternatives.
* **Adopt**: take the idea as it is.
* **Adapt**: take the idea, changed to fit a package that reports to a server over HTTP from inside the application.
* **Skip**: not worth it for our users, with the reason.

## The rule this review starts from: store nothing

The SDK stores nothing in the host application: no files, no cache entries on any driver, no scheduled tasks. 4.4.0 removes what 4.x still stored (the retry buffer and its markers, the gzip marker, the cache entries behind duplicate suppression, the report endpoint throttle, the EXPLAIN interval, the deprecation counters and the CVE hashes) and replaces it with bounded state held in memory. Since 4.4.1 it schedules nothing either: the server asks for a queue depth sample once a minute, and the CVE scan is only scheduled when the application asks for it.

That puts us in line with the other three:

* **Nightwatch** stores nothing in the application. The application writes to a local agent over TCP, and the agent is a separate process that holds its buffer in memory.
* **Flare** stores nothing. Reports, traces and logs wait in memory and are sent when the request or job ends.
* **Sentry** stores nothing by default. It sends each event as it happens. Two opt-in features do write: scheduler monitoring keeps check-in ids in the cache, and the debug logger writes `storage/logs/sentry.log`.

What the SDK can no longer remember between processes, the server has to take over. That list is at the end of this document.

## 1. Hooking into Laravel

| | What it does |
|---|---|
| **LaraBug** | One auto-discovered provider. Exceptions arrive through a `reportable()` callback added once the exception handler is resolved, guarded against Collision resolving the handler twice. Requests through one global terminable middleware plus event listeners. Jobs, commands, scheduled tasks, mail, notifications, cache, outgoing HTTP and Livewire through event subscribers. Nothing scheduled unless the application asks for the CVE scan there. |
| **Nightwatch** | A final provider that registers hooks only when enabled, and defers most of them with `callAfterResolving`. Thin invokable hook classes, each wrapped whole in a try/catch, forward to one core object. Listens to Octane's `RequestReceived` to reset its state, and to the worker's `JobPopping` and `JobProcessing` to reset it per job. |
| **Sentry** | Two providers (errors, tracing). A list of feature modules, each with `isApplicable()`, an active boot and an inactive boot, each step in its own try/catch. The application wires exceptions itself with `Integration::handles()`. Pushes a scope per job and per Octane request, task and tick, and pops it at the end. |
| **Flare** | A thin Laravel provider around a framework neutral one. The application wires exceptions itself with `Flare::handles()`. Recorders subscribe in their own `boot()`. Octane and queue workers run in a "subtask" mode that flushes and resets every recorder after each unit of work. |

Verdicts:

* **Keep** the automatic `reportable()` registration. Nightwatch does the same; Sentry and Flare make the application wire it, which is forgotten often enough that an application looks healthy while reporting nothing.
* **Adopt** resetting state between units of work. Before this branch, under Octane, the request monitor lived as long as the worker, so every request's record carried the queries, counters, route and exception of the requests before it. Context set with `LaraBug::context()` also carried from one job to the next in a queue worker. **Done**: the monitor starts a clean record for every request after the first, an Octane request, task or tick resets the monitor, trace and context, and a worker forgets the context when a job starts.
* **Adopt** "do nothing without a DSN" (Sentry, Flare). Before this branch an application without keys recorded every request, job, command and log line and sent them to a server that refused every one. **Done**.
* **Adapt** small named steps instead of one long `boot()`. The provider was close to 800 lines with every concern inline. **Done**: one method per listener family, the log channel wiring in `Logger\LogChannels`, the keys in a `Support\Credentials` value object. Sentry's full feature module system is more structure than a package of our size needs.
* **Skip** the separate local agent (Nightwatch). It is the best answer to transport overhead, but it is a daemon every customer has to run and supervise, and most of our users are on shared or managed hosting.

## 2. Collecting context

| | What it does |
|---|---|
| **LaraBug** | Exception reports carry the request (server values, headers, cookies, session, old input, parameters), the user, structured frames with source, the trace id and parent trace id, the Livewire component, custom context and the exception's code and fingerprint. Request records carry seven timed stages, queries, cache calls, outgoing HTTP, mail, notifications and Livewire events, all capped. Commands and scheduled tasks carry their queries, cache calls and outgoing calls. |
| **Nightwatch** | Records per event type, joined on the server by trace id and execution id, with execution stages timed the same way we do. User as a lazy value, so recording it never forces authentication to resolve. Query bindings are never recorded. |
| **Sentry** | Events with breadcrumbs (queries, logs, cache, HTTP, jobs), capped at 100. Laravel's `Context` and an exception's own `context()` are attached. User from the `Authenticated` event, and only with PII collection on. |
| **Flare** | Recorders that keep a ring buffer for the next error report and optionally emit spans. The last 100 log lines are attached to a report. Laravel's `Context` and the exception's `context()` are attached. |

Verdicts:

* **Keep** the trace id join instead of breadcrumbs. A request record, its log lines, its jobs and its exception already share a trace id, so the server can show the timeline without each report carrying a copy of it.
* **Adapt** resolving the user safely. Resolving the user can query the database (a session, a "remember me" cookie, a token), and when the database is what failed, that query threw inside the capture and the whole report was lost. **Done**: the user is resolved inside a guard of its own and left out when it cannot be. Nightwatch's lazy value goes further, and is worth considering together with the next item.
* **Adopt, later**: attach Laravel's `Context::all()` and an exception's own `context()` to the report, as Sentry and Flare do. It is a new field, so it needs the server to show it.
* **Adapt, later**: one release value. Exceptions send `release` (a config key the published file only has as a comment), request records send `project_version`, log lines send `logs.release`. A top level `release` key read from `LB_RELEASE`, falling back to the deploy variables Forge, Vapor and Laravel Cloud set (as Nightwatch does), would fill all three.
* **Skip** recording query bindings (Flare's default). Nightwatch and Sentry leave them out by default, and so do we.

## 3. Overhead

| | What it does |
|---|---|
| **LaraBug** | Requests are head sampled (0.1 by default), re-rolled at the exception rate when the response is a 5xx, and the decision is revisited once the route is known. Records are batched in memory and flushed when full and at shutdown. Exceptions are sent synchronously inside the request, with a 15 second timeout. Log lines are flushed when the application terminates. |
| **Nightwatch** | Records always collected into a capped buffer (500), and either sent or dropped at the end according to the sample decision. Exceptions have their own sample rate, and a sampled exception sends the trace collected so far. Sends to the local agent with 0.5 second timeouts. |
| **Sentry** | Sends each event synchronously, with a 5 second timeout and a 2 second connect timeout. Logs and metrics are batched and flushed when the request terminates. String, breadth and body size limits. |
| **Flare** | Reports, traces and logs wait in memory and are sent at `terminate` (or at shutdown, or at the end of a subtask). Trace sampling at 0.1, errors never sampled. Reports are trimmed to 512 KB by ordered strategies. |

Verdicts:

* **Keep** head sampling with the exception re-roll. It is the same idea as Nightwatch's separate exception sample rate, and the record carries its effective rate, so the server's arithmetic stays right.
* **Adopt** collecting nothing when there is nothing to send with. **Done**, see above. Measured locally, an application without keys now pays about what an application without the package pays.
* **Adapt, later, high value**: send exception reports after the response instead of inside the request. Today a slow or unreachable server holds the request up to its timeout. Flare's approach (queue in memory, send at `terminate`, send at once when nothing will terminate) fits us. It needs care around `getLastExceptionId()`, which an error page reads during the request, so it would start as an option. 4.4.0 softens the cost already: after a send that took 2 seconds or got no answer, the process sends nothing for 30 seconds, so only the first request pays.
* **Adapt, later**: a shorter timeout for exception reports (Sentry uses 5 seconds with 2 to connect, we use 15 with 3). Also in the client.
* **Adapt, later**: trim large reports. A request with a large body is sent in full with its exception. Flare trims by strategy, Sentry caps the body by size class.
* **Skip** sending every record type in one envelope to save the separate log send per request: it changes the ingestion API.

## 4. Protecting data

| | What it does |
|---|---|
| **LaraBug** | A glob blacklist over parameter, session, cookie and header keys in exception reports. Request records redact a header list and, only on a 5xx and only when asked, body fields by substring. Query strings, mail recipients and cache key values are never recorded. |
| **Nightwatch** | Redacts a header list (keeping the auth scheme and cookie names) and payload fields. Typed `redact*` and `reject*` callbacks per record type. Bindings, mail bodies and recipients are never recorded. |
| **Sentry** | PII collection off by default (moving to per area data collection settings), a mandatory deny list, a cookie filter for the session, `remember_*` and `XSRF-TOKEN` cookies, and `before_send` hooks. |
| **Flare** | Censors body fields and headers (Cookie and Authorization by default), always censors the session cookie, and offers `filterReportsUsing` and `filterExceptionsUsing`. |

Verdicts:

* **Adopt** redacting credentials in exception reports. Before this branch the `Cookie` header and the session cookie were sent in full with every exception, and either one sent back to the application is that visitor's session. **Done**: exception and failed job reports use the header list request records already used, and mask the session and `remember_*` cookies by name. One class, `Filters\SensitiveRequestData`, holds the rule for both.
* **Adopt** a report filter. **Done**: `LaraBug::filterReportsUsing()` changes or drops a report. A filter that throws sends nothing.
* **Keep** the blacklist, which already covers names and emails, and the conservative request record defaults.
* **Adapt, later**: Nightwatch's typed records for redaction. Our filter receives an array; a typed report object would be clearer, but it is a 5.0 sized change.

## 5. Configuration

| | What it does |
|---|---|
| **LaraBug** | One config file, `LB_*` variables, every key documented with what it costs. A DSN or two keys. |
| **Nightwatch** | A short config file, `NIGHTWATCH_*` variables, runtime switches on the facade (`pause`, `ignore`, `dontSample`). |
| **Sentry** | `SENTRY_*` variables, options validated leniently (an invalid option is logged and ignored rather than thrown). |
| **Flare** | A fluent configuration builder and a `collects` helper that keeps the published file short. |

Verdicts:

* **Keep** the documented config file. It is long, but it answers "what does this cost" in place.
* **Adopt** reading numbers from the config defensively. A value from `.env` arrives as a string; with strict types it would be refused where the code expected an int. **Done**: every number read from the config is cast, with a test that sets them all as strings.
* **Adapt, later**: `environments` only scopes exceptions. Requests, jobs, commands and logs are sent from every environment that has keys. Scoping them too is right, but it changes what a staging environment sends today, so it belongs in 5.0 or behind a setting.
* **Adapt, later**: `except` matches a class exactly. Laravel's `dontReport` and Sentry's `ignore_exceptions` match subclasses. Changing it widens what is skipped, so it also belongs in 5.0.

## 6. Failing safely

| | What it does |
|---|---|
| **LaraBug** | A re-entry guard around capture, every listener wrapped, a process wide backoff that honours 402 and 429 with `Retry-After`, buffers bounded through a rate limit. SDK errors go to `error_log`, or to the server when `report_sdk_errors` asks. |
| **Nightwatch** | Every hook wrapped. Its own errors are reported through itself, and the ones it cannot report go to an optional callback. Reserves memory to report an out of memory error. |
| **Sentry** | Transport failures logged through a PSR logger that is silent by default. Per category rate limits from response headers. Reserves memory for out of memory errors. |
| **Flare** | Every send wrapped, failures only surfaced by its test command. |

Verdicts:

* **Keep** the re-entry guard and the limit backoff. They are stricter than Flare's and match Sentry's.
* **Adopt** never losing a report to the user lookup. **Done**.
* **Adopt** static analysis on the matrix's oldest Laravel too: Larastan caught that the new log channel closures were static, which Laravel 13 accepts and Laravel 11 and 12 refuse. Fixed before it shipped.
* **Adapt, later**: an optional callback for the SDK's own failures, as Nightwatch has, instead of `error_log`.
* **Adapt, later**: reserve a little memory to report an out of memory error (Nightwatch, Sentry).

## 7. Testing

| | What it does |
|---|---|
| **LaraBug** | PHPUnit with Testbench across PHP 8.2 to 8.4, Laravel 11 to 13 and Guzzle 7 and 8, lowest and stable. A fake for users (`LaraBug::fake()` with `assertSent`). |
| **Nightwatch** | PHPUnit with Testbench, random order, a fake ingest and a fake TCP stream, architecture tests (every class final and internal unless allow listed). No fake for users. |
| **Sentry** | Testbench with a `before_send` that captures instead of sending. No fake for users. |
| **Flare** | Pest, fakes for the API, time and ids, kept out of the shipped package. |

Verdicts:

* **Keep** the user facing fake; none of the three offer one.
* **Adopt** static analysis in CI. **Done**: Larastan at level 5 in a job of its own, with a baseline for defensive checks that only apply to some Laravel versions. It is installed in that job rather than in `require-dev`, where its Laravel constraints would lift the lowest version the matrix tests.
* **Adapt, later**: architecture tests that keep internal classes marked `@internal`, so what is public API is written down. New classes on this branch are marked.

## 8. Organising the code

| | What it does |
|---|---|
| **LaraBug** | Monitors, listeners and buffers per execution type, value objects for entries (`QueryEntry`, `CacheEntry`, `MailEntry`). Before this branch: three identical buffer classes, an 800 line provider, no strict types, no static analysis. |
| **Nightwatch** | Hooks, sensors, records, state and ingest as separate layers, every class final, Larastan at the maximum level, no strict types. |
| **Sentry** | Interfaces for transport, HTTP client and integrations, value objects for events, strict types in the core, PHPStan level 9 with a baseline. |
| **Flare** | Recorder contracts and a report middleware pipeline, PHPStan level 8 with baselines, no strict types, nothing final. |

Verdicts:

* **Adopt** strict types. **Done** for every file in `src/` apart from the ones the storage work rewrote for 4.4.0 (the client, compression, the lockfile scan, the leftovers and the flush and prune commands), which follow in a later release.
* **Adopt** one buffer for records of every kind. **Done**: `Support\RecordBuffer` holds batching, the shutdown flush, rate limit handling and retries; the request, command and scheduled task buffers name their config section and their sender.
* **Adopt** removing what does nothing. The job tracking opt in (`Trackable`, `->track()`, `dispatch_tracked()`) has set a property nobody reads since jobs became tracked by default. **Done**: deprecated for removal in 5.0, kept working until then. `JobMonitor` lost a fallback for a buffer it always has.
* **Skip** making classes final in 4.x: the test suite and possibly applications extend some of them.

## Ranked by value for our users

Done on this branch:

1. Collect and send nothing without keys. Every local checkout and CI run with the package installed stopped sending refused batches, and stopped paying for it.
2. Start every Octane request from a clean record and forget the previous execution's context. Octane users had wrong request records and could see one job's context on another job's exception.
3. Keep credentials out of exception reports: credential headers and the session and `remember_*` cookies.
4. Report an exception whose user cannot be resolved instead of losing it.
5. `LaraBug::filterReportsUsing()` to change or drop a report.
6. Strict types, casts for every number read from the config, and Larastan in CI.
7. A smaller provider, one record buffer, and the dead job tracking API deprecated.

Left for later, in order:

1. Send exception reports after the response, with a shorter timeout than 15 seconds.
2. Scope requests, jobs, commands and logs to `environments` (5.0, or behind a setting).
3. Attach Laravel's `Context` and the exception's `context()` to reports (needs the server to show it).
4. One `release` value with deploy variable detection.
5. Trim oversized reports.
6. Match `except` against subclasses (5.0).
7. An optional callback for the SDK's own failures, and reserved memory for out of memory errors.
8. Remove the dead retry loop in the record buffers: the client never throws on a failed send, so the retries never run. That deprecates `requests.max_retries`, `commands.max_retries` and `schedule.max_retries`.
9. Remove the deprecated job tracking API (5.0).
10. Stop applying the DSN by writing it over the config when the client is built; read it where it is needed.
11. Schedule nothing: have the server ask for a queue depth sample once a minute, the way it asks for lockfiles. **Done** in 4.4.1.
12. Declare strict types in the files 4.4.0 rewrote.

## Fixed by the storage work in 4.4.0

These findings were in files another change owned, and 4.4.0 fixes them there:

* **A cache outage lost the exception report.** Duplicate suppression asked the cache before sending, and with Redis down that call threw inside the capture. It is memory now.
* **An `Error` thrown while sending escaped the send.** It is swallowed like any other failure of the send.
* **The gzip answer was remembered in a file.** Bodies are compressed from the first send.
* **The CVE scan needed the cache, a marker file and the scheduler.** Lockfiles are sent after every `composer install` and when the server asks for them.

## What the server would have to take over

Under the store nothing rule the SDK only remembers what one process saw. For the rest:

* **Duplicate suppression** (`sleep`): it used to hold across processes through the cache. 4.4.0 rolls repeats up per process and sends the count with the next report (`repeats`), so a burst across many workers arrives as one report per worker. The server should add those counts up per issue, and answer a burst with a 429 the backoff already honours.
* **Retrying failed sends**: there is no buffer to resend from. Reports already carry `occurred_at`, so the server can place late arrivals; anything sent while it was down is gone, which makes the ingest endpoint's availability, and a status the SDK can read, more important.
* **Throttling the JavaScript report endpoint**: a per process limit is weak. The server should enforce a per project quota on browser reports, or let the browser client post to the server directly with a public key.
* **The EXPLAIN interval**: the SDK cannot remember which statements it explained recently, so the server should either tell it (for example, the hashes it already has a fresh plan for, in the answer to a request batch) or accept repeated plans and keep one.
* **Deprecation counts**: coalescing across processes is gone, so the server should add up the per process counts it receives.
* **CVE scans**: the SDK no longer remembers a lockfile hash, so the server dedupes on the `content_hash` it sends and asks for lockfiles it has not seen lately. An application without traffic still gets a scan after every `composer install`.
* **Queue depth**: without the scheduler, the server asks for a sample once a minute (4.4.1). An application that sends nothing at all is never asked, so the server should also alert on the absence of worker records rather than on a depth sample alone.
* **Gzip support**: the SDK compresses from the first send, so every ingest endpoint has to read gzip.
