# Changelog

All notable changes to `larabug` will be documented in this file

## Unreleased

- Without keys to send with, nothing is collected and nothing is sent. An application that has neither `LB_DSN` nor both `LB_KEY` and `LB_PROJECT_KEY` (a local checkout, a CI run) used to record its requests, jobs, commands and log lines and send them all to a server that refused every one, and could leave them in the retry buffer on disk. Now no listener, middleware or scheduled command is registered, the log channel is not added to the application's stack (it stays defined, so a stack that names it keeps working) and `LaraBug::handle()` sends nothing. Keys set by another provider during boot, from a secrets store for example, are honoured once every provider has booted.
- Under Octane, every request after a worker's first carried the queries, counters, route and exception of the requests the worker had served before it, because the request monitor lived as long as the worker. A request now starts from a clean record, in any runtime that keeps the application in memory, and an Octane request, task or tick also starts with a fresh trace.
- Context set with `LaraBug::context()` and not used by an exception no longer rides along with the next one: an Octane worker forgets it when a request, task or tick starts, and a queue worker when a job starts. A job on the `sync` queue runs inside the execution that dispatched it, and keeps that execution's context.
- An exception is reported when its user cannot be resolved. Resolving the user can run a query (a session, a "remember me" cookie, a token) against the database that is often the reason for the exception, and a failure there used to drop the whole report. The report now goes without the user.
- An exception report, and the report of a job that failed inside a request, no longer carry the request's credentials. The headers in `requests.redact_headers` (`Authorization`, `Cookie`, `Set-Cookie`, `X-Api-Key`, `X-CSRF-Token`, `X-XSRF-Token` and `Proxy-Authorization` by default, the list request records already used) are sent as `***`, and so are the values of the session cookie and of every `remember_*` cookie. Before, the `Cookie` header and the session cookie went out in full, and either one sent back to the application is that visitor's session. The names stay, and so does every other cookie.
- Deprecated, for removal in 5.0: the `LaraBug\Concerns\Trackable` and `LaraBug\Queue\Concerns\Trackable` traits, the `->track()` macro on a dispatch and `dispatch_tracked()`. They have changed nothing since jobs are tracked by default: every job is tracked while `jobs.track_jobs` is on, and one is left out with `jobs.ignore_jobs`. They keep working until then.
- `LaraBug::filterReportsUsing()` changes or drops an exception report before it is sent: the callback receives the report and the throwable, and returns the report to send or `null` for none. A callback that throws sends nothing, so a filter that removes something never lets it through by failing.
- The Composer packages an application runs are scanned for vulnerabilities without a schedule or a lockfile. Every send carries `X-LaraBug-Packages`, a fingerprint of the packages Composer installed (dev packages left out unless `cve.include_dev` is on). A server that has not scanned that list in the last day answers `X-LaraBug-Send-Packages: 1`, and the SDK sends it once, as a `cve_scan` with `source: installed`: after the request, between two jobs, or when the process ends. Off with `LB_CVE_ENABLED=false`.
- The CVE scan is no longer scheduled, and no longer triggered after a request: the server's question above replaces both, so `cve.trigger`, `cve.schedule` and `cve.request_throttle_hours` no longer do anything. The JavaScript lockfile, which there is nothing installed at runtime to read for, is scanned by `php artisan larabug:scan`, which belongs in a deploy script. Deploy a server that asks for the packages before this SDK, or nothing is scanned in between.
- The package no longer adds anything to the application's schedule. Queue depth is sampled when the server asks for it, at most once a minute per project, in its answer to anything the application sends (`X-LaraBug-Send-Queue-Depth`), and the process that was asked measures and sends it after its request or job. Every send says whether it may be asked (`X-LaraBug-Queue-Depth`), following `jobs.depth.enabled` and `environments`. The retry buffer's minute flush is gone with it: what it holds goes out with the next send that succeeds. `larabug:queue-depth`, `larabug:flush` and `larabug:scan` stay as commands to run by hand or from a deploy script. Deploy a server that asks for samples before this SDK, or no depth is sampled in between.

## 4.3.0 - 2026-12-10

- A command and a scheduled task now carry the queries, cache calls and outgoing HTTP calls they made, the way a request does. Their records gain `queries`, `cache` and `outgoing_requests`, each a list of the same entries a request sends, with `start_ms` counted from the start of the run, and beside each list a count of what was left out of it: `queries_dropped`, `cache_dropped` and `outgoing_requests_dropped`. They ride on the record the run already sends, so nothing extra is sent. On by default for every recorded run, which is not sampled: switch it off with `LB_TRACK_RUN_QUERIES=false`.
- A run can last hours, so what it keeps is capped per run by the settings that cap a request (`LB_REQUEST_MAX_QUERIES`, `LB_REQUEST_MAX_CACHE_EVENTS` and `LB_REQUEST_MAX_OUTGOING`, 100, 100 and 50 by default), and memory stays at those caps however much the run does. Up to the cap every entry is kept in order. Past it, queries and outgoing calls keep the slowest ones and two of every statement or call that repeats, with an outgoing call that got no response kept before any that did. Cache operations keep the first ones, since templating the key of every operation past the cap would cost the run more than the list is worth. A statement inside `DB::pretend()` never ran and is not recorded, so `migrate --pretend` carries no queries.
- Workers, schedulers and servers are never recorded this way, whether or not they are in `commands.ignore`: `queue:work`, `queue:listen`, `horizon` and `horizon:*`, `schedule:run`, `schedule:finish`, `schedule:work`, `octane:*`, `reverb:*`, `pulse:*`, `vapor:work`, `nightwatch:agent`, `serve`, `pail`, `tinker` and `larabug:*`. What happens inside one is a job, a task or a request of its own. Nothing an ignored command does is recorded either, so a long running command of your own belongs in `commands.ignore`.
- A scheduled task carries what it did in the scheduler's own process: a closure, an invokable, or a command called from one. A task the scheduler starts as a process of its own, which is every `command()` and `exec()`, does its work there, and carries it on that command's record instead. A command called from a request leaves its queries on the request, where they already are.
- A server that predates these fields ignores them.

## 4.2.1 - 2026-12-09

- A queued mailable or notification whose send was called off is no longer reported as failed. A send can end without going out and without an exception: a `MessageSending` listener returned false (a staging guard, an unsubscribed recipient), or the transport returned nothing for an address it will not mail (a suppression list). Laravel fires no event for either, so both looked like a refused connection, and an application that skips a tenth of its recipients on purpose showed a mailer failing a tenth of the time. When the job Laravel wraps a queued mailable or notification in runs to completion with a send unfinished, the send did not throw (a throw would have failed or released the job), and no mail entry is recorded for it. A send that throws is reported as failed, as before. So is an unfinished send in a request, a command or a job of the application's own, where the application may have caught the exception itself.

## 4.2.0 - 2026-12-08

- Exception reports carry the exception's code as a string in `exception.code`, so the server can keep apart two exceptions thrown from the same line with different codes, such as a deadlock and a missing table (a database exception's code is its SQLSTATE). It is left out when the code is 0 or empty. A failed job's record carries it the same way, where it used to send the code as it was, 0 included.
- An application can now decide how exceptions are grouped into issues with a fingerprint, sent in `exception.fingerprint`. An exception class names its own by implementing `LaraBug\Concerns\Fingerprintable`, and `LaraBug::fingerprintUsing()` registers a callback that receives the throwable and returns a fingerprint or `null`. The exception's own answer wins. A fingerprint is cut to 190 characters, and one that is empty or not valid UTF-8 is left out. A callback or method that throws leaves the report without a fingerprint and never stops it being sent. Failed job records carry the same fingerprint as the handler's report. JavaScript errors carry neither field.
- A server that predates either field ignores it, so nothing changes until the server uses them.

## 4.1.0 - 2026-12-04

- Bodies of 1 KB or more are sent gzip compressed, which takes a batch of telemetry to about a tenth of its size (a batch of a hundred requests goes from 190 KB to 24 KB). Only to a server that has said it reads gzip, with `Accept-Encoding: gzip` on its answers: until it has, every body goes as it is, so a self hosted server from before compression never receives one. That server would not answer with a 415 but with a 404 or a 422, having found no project or no exception in the body. What the server said is remembered in `storage/larabug/accepts-gzip`. A compressed body the server could not read (a 400, 413 or 415, or a refusal without the header from a server that no longer reads gzip) is sent once more as it is, and the server is not sent gzip again until it says it reads it. Switch it off with `LB_COMPRESS=false`, or move the threshold with `LB_COMPRESS_THRESHOLD` (in bytes). Without the zlib extension nothing is compressed. Compressing costs about 0.6 ms per hundred requests.

## 4.0.5 - 2026-11-28

- No change to the package itself. Its test suite no longer leaks from one test into the next: a log line a test left in the buffer was sent when the garbage collector reached its handler, during some later test, where it paused that test's retry buffer or started a trace. Which test that was depended on the collector, so the suite failed on some PHP, Laravel and Guzzle versions only. CI also retries installing PHP, which now and then failed before any test ran.

## 4.0.4 - 2026-11-28

- A LaraBug server in trouble is given one worker at a time instead of all of them. A send holds its PHP-FPM worker until the server has answered, so a server that took seconds to answer took the whole pool with it, and the 30 second pause after an unreachable server ended with every process finding out for itself at once. A server that takes 2 seconds or longer to answer (`retry_buffer.slow_answer`, `LB_RETRY_BUFFER_SLOW_ANSWER`, 0 to switch it off) now pauses sending for 30 seconds like one that cannot be reached, with new events going straight to the retry buffer. When a pause runs out, one process sends while the others keep buffering until it has an answer in good time. A flush stops at a slow answer too, the CVE scan waits for the pause to end, and connecting to the server is capped at 3 seconds.
- The CVE check no longer reads the lockfiles after every request. Its once per process flag does not survive a request under PHP-FPM, so `composer.lock` and the JavaScript lockfile were hashed after every response, with the worker still held. What `stat` says about the lockfiles is now remembered in `storage/larabug/cve-settled` for as long as nothing can be due for them, which leaves a `stat` per lockfile and the read of that one small file per request, and no cache call at all. A lockfile that changes is still noticed on the next request, and one written within the last second is still hashed, since modification times count in whole seconds.
- Booting the package no longer does work a web request never uses. On every request it resolved the scheduler to register its three scheduled commands (which also runs the schedule the application defines), the view factory and the Blade compiler, and registered its route again although the route cache already held it. The scheduled commands are now added when the schedule is asked for, the views and the `@larabugJavaScriptClient` directive when a view is rendered, and the route only when routes are not cached. Nothing changes for `schedule:run`, for views or for the route itself.
- Cache keys are no longer templated for requests that are not recorded. Every cache call of every request had its key templated inside the request, although nine in ten requests are never sent at the default sample rate, and calls past `max_cache_events` were templated and then dropped. The hit and miss counters still count every call. A failed request that is only kept by the exception sample rate now carries its cache counters without the individual calls, the same as it carries no queries.
- A DSN keeps its port. `LB_DSN=https://login:project@larabug.example:8443/api/log` was read as `https://larabug.example/api/log`, so a self hosted or local server on any port but 80 or 443 never received anything.

## 4.0.3 - 2026-11-21

- The package no longer reports its own `larabug:flush` as a scheduled task. It runs every minute behind a `when()` that is false while the retry buffer is empty, so every skip used to send a record: about 1,440 a day per application, counted against the quota and shown as an all-grey row in Scheduled tasks. The flush is now left out whether it runs or is skipped, and it is still not reported as a command.

## 4.0.2 - 2026-11-13

- Every request to the LaraBug server now carries an `X-LaraBug-Sdk` header with the SDK, PHP and Laravel versions as product tokens, such as `larabug-php/4.0.2 php/8.4.27 laravel/13.42.0`. That covers exceptions, every telemetry stream, queue depth samples, CVE scans and the retry buffer's flush. The SDK version comes from Composer and is `unknown` when Composer does not list the package. It is worked out once per process.
- A flushed event carries the version that sent it. The retry buffer still keeps the body alone, so an event kept by an older SDK goes out with the current header.
- The `User-Agent` is now `LaraBug-Package/<sdk version>` instead of `LaraBug-Package`.

## 4.0.1 - 2026-11-13

- Guzzle 8 is supported next to Guzzle 7 (`^7.8 || ^8.0`). A new Laravel 13 application ships with Guzzle 8, so `composer require larabug/larabug` now installs there without `-W`. Laravel 11 and 12 stay on Guzzle 7, which they require.
- A job that failed in a queue worker is recorded again on Guzzle 8. Its record read the request headers with `getallheaders()`, which the CLI does not have. Guzzle 7 installed a polyfill for it and Guzzle 8 does not, so the listener threw. Laravel's own failed job listener runs after LaraBug's, so the job was also missing from `failed_jobs`. The headers now come from Laravel's request, filtered with the `blacklist` like an exception report's, and only when a job fails inside an HTTP request (on the `sync` queue, for instance). A worker serves no request and sends none, as before.
- A send that fails without any answer from the server, where Guzzle throws a plain `RequestException` rather than a connection error, is kept in the retry buffer again on Guzzle 8. Guzzle 8 moved `getResponse()` to `ResponseException`, so the client threw an `Error` instead and the payload was lost.
- A `verify_ssl` set to `null` means verify, on Guzzle 8 as on Guzzle 7. Guzzle 8 rejects a `null` for its `verify` option, which dropped every report.

## 4.0.0-beta.23 - 2026-11-13

- No more PHP 8.5 deprecations from the package. Registering the exception handler called `SplObjectStorage::contains()` and `attach()`, which PHP 8.5 deprecates, so every boot added two lines to the application's deprecations log (and to LaraBug, when deprecations are shipped). It now uses array access on the storage, which works on every supported PHP version.
- A queued job with no uuid in its payload and no id from its driver no longer uses `null` as an array key when its record is built, which PHP 8.5 deprecates as well. Its record is unchanged.

## 4.0.0-beta.22 - 2026-11-13

- Mail sent through any transport that extends Symfony's `AbstractTransport` (SMTP, Postmark, Mailgun, SES, Resend and the rest) is no longer counted twice, once as sent and once as failed. Those transports send a clone of the message, so the sent event never found the mark its sending event left, and the mark was reported as a failed send when the job, command or request ended. Every such send showed as a 50% failure rate. Only the array and log transports were unaffected.
- The sent event now finds its mark by the message's class, subject and addresses when it carries a clone. Nothing is added to the outgoing mail. A send that throws is still recorded as failed, also when the same message is sent again right after.
- A failed job's record no longer carries an exception the application would not report. The record goes to the server without going through the exception handler, so an exception excluded with `$dontReport`, `dontReportWhen()`, `ShouldntReport`, an overridden `shouldReport()` or LaraBug's own `except` list still opened an issue, once per failed job. The job is still recorded as failed with its status, attempts and duration, only without `exception`.
- The handler is asked the way `report()` asks it, but without spending an attempt of a `throttleUsing()` limit and without counting an exception it already reported under `dontReportDuplicates()` as excluded. A handler that throws while deciding leaves the exception on the record.

## 4.0.0-beta.21 - 2026-11-12

- Events the LaraBug server could not take are no longer lost. On a 5xx, or when the server cannot be reached at all, the payload is written to a retry buffer on local disk (`storage/larabug/retry-buffer` by default, `retry_buffer.path` or `LB_RETRY_BUFFER_PATH`) and sent again, oldest first, on the next send that succeeds. A web request sends it on shutdown, after the response has gone out. A console process sends up to 50 right away.
- `larabug:flush` sends everything waiting. It is scheduled every minute on every server, and only starts when something is waiting. It takes a file lock, so two processes never send the same event, stops at the first 5xx, unreachable server or 429, and always exits 0.
- A `Retry-After` on a 5xx is honoured: until then nothing is sent and new events go straight to the buffer. The wait is capped at 10 minutes. A server that cannot be reached holds sends the same way for 30 seconds, so during an outage only the first send waits for the connection to time out. It never shortens a longer wait already in place.
- The buffer holds at most 500 events, 5 MB and a day by default (`retry_buffer.max_events`, `max_bytes`, `max_age`). Past the age bound an event is dropped. Past the count or size bound the oldest telemetry goes first and exceptions only once no telemetry is left, so an outage's request and log batches cannot push out the exceptions it caused. A 4xx is never kept, and a 429 or 402 is still left to the backoff. CVE scans and queue depth samples are never kept. What is written is the payload as it would have been sent, after the data filters, and never the login key. Every failure in the buffer is swallowed.
- Exception and JavaScript error reports now carry a top level `occurred_at` (ISO 8601, UTC), taken when the exception is captured, so one sent late from the retry buffer keeps the time it happened. A server that does not know the field ignores it and uses the time the report arrived. Telemetry streams are unchanged, since their records carry their own times.
- With the buffer on, a log or queue job batch refused with a 5xx is no longer retried in process (`logs.max_retries`, `jobs.max_retries`), since the buffer already keeps it. Set `LB_RETRY_BUFFER_ENABLED=false` to go back to dropping, and to those retries.

## 4.0.0-beta.20 - 2026-11-12

- The README shows the test status of `v4`, as the Forgejo runner reports it on the commit. No change to the package itself.

## 4.0.0-beta.19 - 2026-11-09

- `larabug:queue-depth` no longer exits with code 1 when the LaraBug server cannot be reached, times out or answers with an error. It warns, sends nothing and exits 0, so the scheduler stops reporting `Scheduled command [...] larabug:queue-depth failed with exit code [1]` for an outage on the server's side. The samples are not kept: the next minute measures again.
- The command now says which queues it skipped and why: a connection that is not configured, a driver with no queue to measure (`sync`, `null`, `deferred`, `background`), a failover connection that sends to one of those first, or a broker that could not be measured (an unreachable Redis, a missing `jobs` table), with the exception's class and message. Those queues were already left out silently. `QueueDepthSampler::skipped()` returns the same list after `sample()`.
- An exception that is not about measuring a queue or reaching the server still reaches Laravel's exception handler, and so LaraBug, as before.

## 4.0.0-beta.18 - 2026-10-23

- CVE scans now include the application's JavaScript lockfile, so npm advisories can be raised next to Composer ones. The first of `package-lock.json`, `pnpm-lock.yaml` and `yarn.lock` in the application's root is sent as `npm_lock` in the same `cve_scan` as `composer_lock`, which is unchanged. A project without a `composer.lock` sends `npm_lock` alone. A server that does not know `npm_lock` ignores it.
- `npm_lock` carries the `content_hash` (sha256 of the raw lockfile), the `lockfile` it came from, the unique pairs of `name` and `version` in `packages` with a `dev` flag, the `node_version` from `.nvmrc` or `engines.node` in `package.json` (null when neither is there), the `environment` and `source` set to `php-sdk`. One name can appear with several versions. A pair is only dev when every copy of it is.
- `package-lock.json` is read in lockfile v1, v2 and v3, and `yarn.lock` in both the v1 and the berry format, without new dependencies. `pnpm-lock.yaml` is only read when the application has `symfony/yaml` installed. Without it pnpm is skipped with a debug log line and the next lockfile is tried. `yarn.lock` has no dev flags, so there, and in pnpm v9, a package is marked dev when `package.json` lists it in `devDependencies` only, which reaches the top level names and not what they pull in. Git, file and link dependencies are left out, since no advisory matches them and their version can name a private repository. A malformed lockfile is not sent and never throws.
- Dev packages are always sent and flagged, whatever `cve.include_dev` says, which still only applies to `composer.lock`.
- The request trigger keeps a last sent hash per lockfile, so a change to either one sends a scan again. Upgrading sends one scan for an application with an npm lockfile. The trigger now hashes the lockfiles first and only parses one when a scan is due, so a request no longer parses `composer.lock` (or the npm lockfile) every time. `larabug:scan` says how many npm packages it sent and from which lockfile.
- `LB_CVE_NPM=false` (`cve.npm`) scans `composer.lock` alone. `LB_CVE_ENABLED=false` still turns all CVE scanning off.

## 4.0.0-beta.17 - 2026-10-20

- A deprecation's fingerprint no longer changes with the values in its message. PHP puts the value in many of them, such as `Implicit conversion from float 6360.067887183333 to int loses precision`, so one line of code raised a new deprecation for every value. That defeated the coalescing, sent every occurrence, and opened an issue per value on the server. Numbers (integers, floats, scientific notation and hex) are now replaced with `{number}` and quoted strings with `{string}` before fingerprinting. Class, property and method names are kept, quoted ones included, since they tell one deprecation from another.
- The fingerprint is now the md5 of the file, the line and the normalised message, in that order. Every deprecation therefore gets a new fingerprint once after upgrading.
- `message` is still the message as raised, so an issue shows a real example. `extra.larabug_deprecation` gains `normalised_message`, which the server may ignore.

## 4.0.0-beta.16 - 2026-10-19

- Deprecations are now coalesced across requests and processes through the application's cache, instead of within one process. A request served by PHP-FPM forgets everything when it ends, so a deprecation on a hot path used to be sent at least once per request, and twice when it repeated within one. Now one record per deprecation is sent per `logs.deprecations.interval` for the whole application (or per server with the `file` store), carrying the occurrences every process counted since the last one.
- Whichever process first hits a deprecation once the interval has passed takes a lock in the cache and sends the record, with its own occurrences plus the shared count. Every other process adds what it counted to the shared count when its request ends, when a worker stops, or when it shuts down. The cache is used once per deprecation per request, never per occurrence, and without the store's events, so it never shows up as a cache call on the request. With the `database` store it does run a few queries.
- The store is the default cache store, or the one named by `logs.deprecations.cache_store` (`LB_LOG_DEPRECATIONS_CACHE_STORE`). An `array` or `null` store is not shared between processes, so each process then counts for itself as in beta.14. A store that fails does the same for the rest of the process.
- The first record of a deprecation can now carry a `count` above 1, when other processes counted occurrences while another held the lock. Occurrences counted after a deprecation's last record are only sent once it occurs again after the interval, so a deprecation that stops occurring loses that tail. The shared count expires after a week, or twice the interval if that is longer.
- `source` is now always `php`. Laravel has no deprecation path of its own to tell apart from PHP's, and `laravel` only ever labelled lines written to the deprecations channel directly. A deprecation inside the framework shows by its `vendor/laravel/framework/` path.

## 4.0.0-beta.15 - 2026-10-19

- The Boost skill and guideline now say that HTTP requests (sampled at a tenth), artisan commands, scheduled tasks and logs are on by default, which they already were. They used to call these streams opt-in and told an agent never to switch one on. Query plans (`LB_QUERY_EXPLAIN`) remain the one opt-in.
- The `logs` section of `config/larabug.php` and the Boost skill no longer describe naming `larabug-logs` in `LOG_STACK` as the way to turn logs on. The package adds the channel to the default log channel itself, and `LB_LOGS_ENABLED=false` turns it off. No behaviour changes in this release.

## 4.0.0-beta.14 - 2026-10-19

- PHP and Laravel deprecations are now shipped to LaraBug. Laravel writes them to the channel named by `logging.deprecations.channel` (`LOG_DEPRECATIONS_CHANNEL`), which is null by default, so they were discarded before the log stack ever saw them. When that setting is null, `'null'` or names a channel that does not exist, it now points at the package's `larabug-deprecations` channel. When it names a channel, that channel keeps writing and LaraBug is stacked next to it. A channel the application defines as `logging.channels.deprecations` itself is extended the same way. `logging.deprecations.trace` is left to Laravel, and a deprecation logged with its trace carries it in `context.trace`, with paths relative to the application.
- A deprecation fires on every call, so it is not shipped once per occurrence. The first occurrence of each one in a process is sent, and after that at most one record per `logs.deprecations.interval` seconds (3600 by default) carrying the number of occurrences it stands for. A queue worker sends what it coalesced from its loop once the interval has passed, and all of it when it stops. Every process sends the rest when it shuts down.
- Deprecation records go through the `logs_batch` stream as warnings on the `deprecations` channel, with the message stripped of Laravel's file and line. `extra.larabug_deprecation` carries the `fingerprint` (md5 of message, file and line), the `file` relative to the application (a package keeps its `vendor/` path), the `line`, the `count` and the `source`. The source is `php` for a deprecation raised by PHP and handed over by Laravel's error handler, and `laravel` for a line written to the deprecations channel directly.
- They count against the same telemetry allowance as other log lines. `LB_LOG_DEPRECATIONS=false` turns them off, and they follow `LB_LOGS_ENABLED` otherwise. A deprecations channel that is a stack including `larabug-logs` no longer ships them through it, so they are never sent once per occurrence as ordinary lines.

## 4.0.0-beta.13 - 2026-10-19

- Slow SELECTs can now carry a summary of their query plan, so the server can tell a statement that scans a whole table for want of an index from one that is merely slow. This is opt-in and off by default: set `LB_QUERY_EXPLAIN=true` (`queries.explain.enabled`). When on, LaraBug runs plain `EXPLAIN` on MySQL and MariaDB, and `EXPLAIN (FORMAT JSON)` on Postgres, against the same connection with the original bindings. It never runs `EXPLAIN ANALYZE`, so the query is not executed again. Other drivers are never explained.
- Only a query already kept on a sampled request is considered, and only when it is a single read only SELECT (no `FOR UPDATE` or `FOR SHARE`, no write inside a CTE, not inside `DB::pretend()`) that took at least `queries.explain.min_duration_ms` (100 by default). Each statement is explained at most once per `queries.explain.interval` seconds (3600 by default). The interval is claimed with `Cache::add` on the default cache store so it holds across processes, and is kept in the process itself when there is no cache store.
- The EXPLAIN runs after the response has been sent, when the request record is assembled, so it never delays the query or the response. LaraBug's own EXPLAIN is never recorded or explained. A failing EXPLAIN is swallowed, and reported as a `buffer_error` only with `jobs.report_buffer_errors` on. MariaDB caps it at one second with `SET STATEMENT max_statement_time`. MySQL and Postgres run it uncapped, because MySQL's `max_execution_time` does not apply to `EXPLAIN` and Postgres can only scope a `statement_timeout` to one statement inside a transaction.
- The query's entry in `sql` gains an optional `plan` object with `driver`, `full_scan`, `table`, `rows_estimate`, `key`, `possible_keys` and `explained_at`. On MySQL and MariaDB a table is scanned when a row has type `ALL`, or `index` with no possible key, and the fields come from the scanning row expected to read the most. On Postgres it is scanned when the plan has a `Seq Scan` node, the fields come from the largest one, and both keys are null. Bindings, values and the raw plan are never sent.

## 4.0.0-beta.12 - 2026-10-19

- Calls the application makes through Laravel's `Http` client now carry a W3C `traceparent` for the current request, job, command or scheduled task, so a second monitored application they reach records itself as its child. It is sent only to hosts listed in `requests.trace_propagation_targets` (`LB_TRACE_PROPAGATION_TARGETS`, comma separated). The list is empty by default, which sends it nowhere, so a trace id never reaches a third party unless its host is listed.
- A target is an exact host such as `api.example.com`, or `*.example.com` for any host below example.com but not example.com itself. Hosts are compared case insensitively and without the port. No target is read as a regular expression.
- A `traceparent` the call already carries is kept, and a call made while no trace has started gets none. Guzzle used directly, outside the `Http` facade, is not reached and never sends the header. LaraBug's own reports are unaffected.
- A queued job and a scheduled task now start their trace when they begin instead of on first use, so a call they make before anything else is reported already carries it.

## 4.0.0-beta.11 - 2026-10-19

- An attempt after a job's first is never sampled out by `jobs.sample_rate`. An earlier attempt may have been reported as `released` or `processing`, and the server keeps the last record it was sent, so a dropped completion left the job looking released or stuck until the server's sweep marked it abandoned. Such a record carries a `sample_rate` of 1.0. This costs volume: with a sample rate below 1.0, every retried job that completes is now sent.
- With `jobs.track_processing` on, a processing record is now kept or dropped together with its attempt's completion. Before, every processing record was sent while its completion could be sampled out, which left the job looking stuck. Whether an attempt is kept is now decided by its job's uuid instead of a random draw, so both records get the same answer.

## 4.0.0-beta.10 - 2026-10-19

- A job that fails itself with `$this->fail()` without throwing is now reported once, as `failed`. Laravel fires the processed event after the failed one for such a job, so it used to be followed by a `completed` record as well.
- An attempt that ends without a processed, failed or release event, such as a job that releases itself and then throws, no longer leaves its times and duration in memory for the life of the worker. They are dropped when the next job off a real queue starts. The same goes for the duration kept for a job released after an exception. Such an attempt still sends no record of its own.

## 4.0.0-beta.9 - 2026-10-19

- Completed and failed queue job records now always carry `available_at` and `reserved_at`. Both are recorded when a job starts, whether or not its processing record is sent, so under the default config (where `jobs.track_processing` is off) the server can still tell when a job was due and how long it waited. `jobs.track_processing` only decides whether the processing record itself is sent.
- A job that releases itself with `$this->release()` is now reported with status `released` instead of `completed`. The record carries the attempt's `duration_ms`, `memory_usage` and mail, and no `completed_at`. Laravel does not keep the delay a job releases itself with, so the `available_at` of a released record is the moment the job was released, not the moment it is due again.
- A released record is never sampled out by `jobs.sample_rate`, and it is sent with `jobs.track_completed` off too, so the server does not keep the attempt before it as the job's last state.
- The attempt after a release reports its own `reserved_at`. Its `available_at` is the first dispatch's, as in beta.8, unless it was released after an exception with a backoff Laravel reports.
- The times of an attempt are forgotten once it ends, including when its record is sampled out or not sent. Before, with `jobs.track_processing` on, a completed record that was sampled out kept them for the life of the worker. The due time of a retry released after an exception is kept for the 1000 most recent releases only, since another worker may pick the retry up.

## 4.0.0-beta.8 - 2026-10-19

- Without Horizon a queue job's `available_at` now comes from the payload's `createdAt`, which Laravel writes itself, plus its `delay`. Before, a job without Horizon's `pushedAt` reported the moment a worker picked it up, the same as its `reserved_at`. `pushedAt` is still preferred when it is there, and a job carrying neither still reports the moment it was picked up.
- Laravel writes `createdAt` and `delay` into the payload from 12.11. On Laravel 11, and on 12 before 12.11, a job without Horizon still reports the moment it was picked up, and a delayed job pushed through Horizon reports its push time without the delay.
- A job that throws and is released for a retry no longer repeats the first attempt's `reserved_at` and `available_at` when the same worker runs it again. Its next attempt's `available_at` is the release time plus the backoff, which Laravel puts on `JobReleasedAfterException` from 12.48. Before 12.48, or when another worker picks the retry up, the next attempt reports the `available_at` of the first dispatch.
- A job that releases itself with `$this->release()` still reports the `available_at` of the first dispatch on its next attempt, since Laravel does not expose the delay it was released with.

## 4.0.0-beta.7 - 2026-10-19

- A queue job's `available_at` is now when the job became due instead of when it was dispatched. For a job dispatched with a delay that is its push time plus the payload's `delay`, so a deliberately delayed job no longer looks like one that waited for a worker the whole time. A job dispatched without a delay reports its push time, as before.
- The push time is the payload's `pushedAt`, which Horizon writes. Without it `available_at` is still the moment a worker picked the job up.
- A job released back onto the queue keeps its original payload, so its later attempts report the `available_at` of the first dispatch, not the end of the release backoff.

## 4.0.0-beta.6 - 2026-10-19

- Queue depth is now sampled from the scheduler once a minute by `larabug:queue-depth` and sent as a `queue_depth_batch`. Each sample carries the pending, delayed and reserved counts and when the oldest pending job was queued, so a queue nobody drains shows up even though no worker reports on it. The finer counts are null on Laravel versions whose queues do not provide them.
- The default connection's queue is measured, along with every queue Horizon supervises in the current environment. `jobs.depth.queues` takes a list of `connection:queue` strings that replaces that discovery. `LB_QUEUE_DEPTH=false` turns it off, and it follows `LB_TRACK_JOBS` otherwise. It needs `schedule:run` to be running.
- The command exits with a failure code when the samples could not be sent. A server that does not know the type yet answers 422, which is not treated as a failure.

## 4.0.0-beta.5 - 2026-10-19

- A 429 from the server now holds the refused stream instead of being ignored. The hold follows `Retry-After` (seconds or an HTTP date), else `X-RateLimit-Reset`, else 30 seconds, and never lasts longer than a minute. Only the refused stream waits: exceptions keep being reported while telemetry is rate limited, and the other way round.
- Telemetry refused with a 429 is no longer discarded. Queue jobs, log lines, requests, commands and scheduled tasks go back into their buffer, keep collecting during the hold, and are sent once it has passed. Each buffer holds at most ten batches. Past that the oldest records are dropped and, with `jobs.report_buffer_errors` on, reported as a `buffer_error` with `lost_events` once sending resumes. A web request that ends during a hold loses what it buffered rather than waiting.
- An exception refused with a 429 holds exception reporting for the same short window, the way a 402 does for the billing limit. Exceptions raised inside that window are not sent.
- `larabug:test` and `larabug:scan` say when the project is being rate limited.
- A 402 behaves exactly as before.

## 4.0.0-beta.4 - 2026-10-19

- Buffered queue job records are now sent once `jobs.flush_interval` has passed even while the worker sits idle. Before, the interval was only checked when the next job came in, so the tail of every burst waited for more work.
- A worker that stops, gracefully or by killing itself over a timed out job, flushes its buffer first. A timed out job's kill skips the shutdown function, so those records used to be lost.

## 4.0.0-beta.3 - 2026-10-13

- Outgoing mail is now recorded wherever it is sent, not only from HTTP requests. Each message belongs to the innermost execution that sent it: a queue job, else an artisan command, else the request. Completed and failed job records and command records carry `mail` and `mail_sent`, and job records carry the `sample_rate` they were kept at.
- A queued mailable or queued notification is recorded by the worker that delivers it, with `queued = 1` and the real mailable or notification class. With job tracking on, the request that dispatched it no longer records a marker for it; with job tracking off, it still does.
- A send that never completes is recorded as failed on the job or command it started in, the same as on a request.
- A notification sent over the mail channel is now recorded as mail too, named after the notification class, as well as in the notification stream.

## 1.3.1 - 2019-10-11

- Cleanups & L6
