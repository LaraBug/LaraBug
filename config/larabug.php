<?php

return [
    /*
    |--------------------------------------------------------------------------
    | DSN (Data Source Name)
    |--------------------------------------------------------------------------
    |
    | You can use a single DSN string to configure LaraBug instead of
    | individual keys. Format: https://login-key:project-key@host/path
    | Example: https://abc123:def456@www.larabug.com/api/log
    |
    | If DSN is set, it will take precedence over individual keys below.
    |
    */
    'dsn' => env('LB_DSN'),

    /*
    |--------------------------------------------------------------------------
    | Login key
    |--------------------------------------------------------------------------
    |
    | This is your authorization key which you get from your profile.
    | Retrieve your key from https://www.larabug.com
    |
    */
    'login_key' => env('LB_KEY', ''),

    /*
    |--------------------------------------------------------------------------
    | Project key
    |--------------------------------------------------------------------------
    |
    | This is your project key which you receive when creating a project
    | Retrieve your key from https://www.larabug.com
    |
    */
    'project_key' => env('LB_PROJECT_KEY', ''),

    /*
    |--------------------------------------------------------------------------
    | Register the exception handler
    |--------------------------------------------------------------------------
    |
    | Report exceptions automatically, so an application does not have to wire
    | LaraBug into its own exception handler. Disable this if you want to call
    | LaraBug::handle() yourself and decide per exception whether to send it.
    |
    */
    'register_exception_handler' => env('LB_REGISTER_EXCEPTION_HANDLER', true),

    /*
    |--------------------------------------------------------------------------
    | Environment setting
    |--------------------------------------------------------------------------
    |
    | This setting determines if the exception should be send over or not.
    |
    */
    'environments' => [
        'production',
    ],

    /*
    |--------------------------------------------------------------------------
    | Project version
    |--------------------------------------------------------------------------
    |
    | Set the project version, default: null.
    | For git repository: shell_exec("git log -1 --pretty=format:'%h' --abbrev-commit")
    |
    */
    'project_version' => null,

    /*
    |--------------------------------------------------------------------------
    | Report endpoint rate limit
    |--------------------------------------------------------------------------
    |
    | The JavaScript client posts its reports to /larabug-api/javascript-report,
    | which is open to every visitor by necessity. The LaraBug server limits
    | what it takes per account. Set this, in Laravel's "attempts,minutes"
    | form, to also put Laravel's throttle in front of the endpoint, per IP
    | address. That throttle keeps its counters in your cache, which LaraBug
    | otherwise never writes to, so it is off unless you set it.
    | Default: null
    |
    */
    'report_throttle' => env('LB_REPORT_THROTTLE'),

    /*
    |--------------------------------------------------------------------------
    | Lines near exception
    |--------------------------------------------------------------------------
    |
    | How many lines to show near exception line. The more you specify the bigger
    | the displayed code will be. Max value can be 50, will be defaulted to
    | 12 if higher than 50 automatically.
    |
    */
    'lines_count' => 12,

    /*
    |--------------------------------------------------------------------------
    | Lines near each stack frame
    |--------------------------------------------------------------------------
    |
    | How many lines of source to send around each frame of the stack trace,
    | on both sides of the frame's own line. Smaller than lines_count on
    | purpose, since this window is repeated per frame. Values above 25 fall
    | back to 5.
    |
    */
    'frame_lines_count' => 5,

    /*
    |--------------------------------------------------------------------------
    | Frames carrying code
    |--------------------------------------------------------------------------
    |
    | How many frames of the stack trace carry a window of source. Frames
    | beyond this keep their file, line and function; only the source stops.
    | Keeps the payload bounded on deep traces.
    |
    */
    'max_code_frames' => 20,

    /*
    |--------------------------------------------------------------------------
    | Prevent duplicates
    |--------------------------------------------------------------------------
    |
    | Set the sleep time between duplicate exceptions. This value is in seconds, default: 60 seconds (1 minute)
    |
    | The first occurrence of an exception is sent at once. Repeats of it in
    | the same process within this window are counted, not sent, and the
    | count goes out as `repeats` on the next report of that exception, or at
    | the end of the request, job or process. Counted in memory, never in your
    | cache: under PHP-FPM a request rolls up its own repeats, a queue worker
    | or an Octane worker rolls them up across jobs and requests.
    |
    */
    'sleep' => 60,

    /*
    |--------------------------------------------------------------------------
    | Exception sampling
    |--------------------------------------------------------------------------
    |
    | The share of the exceptions Laravel's exception handler reports that is
    | sent, between 0 and 1. Below 1, every report sent carries its
    | `sample_rate`, so LaraBug can count what was left out. An exception the
    | application hands to LaraBug itself, through LaraBug::handle(), is never
    | sampled out.
    | Default: 1.0 (every exception)
    |
    */
    'exceptions' => [
        'sample_rate' => env('LB_EXCEPTIONS_SAMPLE_RATE', 1.0),
    ],

    /*
    |--------------------------------------------------------------------------
    | Skip exceptions
    |--------------------------------------------------------------------------
    |
    | List of exceptions to skip sending.
    |
    */
    'except' => [
        'Symfony\Component\HttpKernel\Exception\NotFoundHttpException',
    ],

    /*
    |--------------------------------------------------------------------------
    | Key filtering
    |--------------------------------------------------------------------------
    |
    | Filter out these variables before sending them to LaraBug
    |
    */
    'blacklist' => [
        '*authorization*',
        '*password*',
        '*token*',
        '*auth*',
        '*verification*',
        '*credit_card*',
        'cardToken', // mollie card token
        '*cvv*',
        '*iban*',
        '*name*',
        '*email*'
    ],

    /*
    |--------------------------------------------------------------------------
    | Release git hash
    |--------------------------------------------------------------------------
    |
    |
    */
    // 'release' => trim(exec('git --git-dir ' . base_path('.git') . ' log --pretty="%h" -n1 HEAD')),

    /*
    |--------------------------------------------------------------------------
    | Server setting
    |--------------------------------------------------------------------------
    |
    | This setting allows you to change the server.
    |
    */
    'server' => env('LB_SERVER', 'https://www.larabug.com/api/log'),

    /*
    |--------------------------------------------------------------------------
    | Verify SSL setting
    |--------------------------------------------------------------------------
    |
    | Enables / disables the SSL verification when sending exceptions to LaraBug
    | Never turn SSL verification off on production instances
    |
    */
    'verify_ssl' => env('LB_VERIFY_SSL', true),

    /*
    |--------------------------------------------------------------------------
    | Compression
    |--------------------------------------------------------------------------
    |
    | A body of `threshold` bytes or more is sent gzip compressed, which takes
    | a batch of telemetry to about a tenth of its size. Compressed in memory,
    | never written anywhere. A body a server could not read compressed (a
    | self hosted server from before compression) is sent again as it is, and
    | the process sends that server nothing compressed afterwards. Needs the
    | zlib extension, without which nothing is compressed.
    |
    */
    'compression' => [
        'enabled' => env('LB_COMPRESS', true),
        'threshold' => env('LB_COMPRESS_THRESHOLD', 1024),
    ],

    /*
    |--------------------------------------------------------------------------
    | A server in trouble
    |--------------------------------------------------------------------------
    |
    | A send holds its worker until the server has answered. After a send that
    | got no answer, or one that took slow_answer seconds or longer, the
    | process sends nothing for thirty seconds, and after a 5xx with a
    | Retry-After header for as long as it asks, up to ten minutes. What it
    | would have sent meanwhile is dropped. Kept in memory: under PHP-FPM that
    | is the rest of the request, in a queue worker or under Octane it
    | outlives it. Set slow_answer to 0 to only count a server that does not
    | answer at all.
    |
    */
    'slow_answer' => env('LB_SLOW_ANSWER', env('LB_RETRY_BUFFER_SLOW_ANSWER', 2)),

    /*
    |--------------------------------------------------------------------------
    | Retry buffer (deprecated)
    |--------------------------------------------------------------------------
    |
    | LaraBug no longer keeps anything in your application, on disk or in your
    | cache, so there is no retry buffer anymore. A send the server could not
    | take is retried within the process where the sender does so, and then
    | dropped. These keys and their LB_RETRY_BUFFER_* variables are accepted
    | and ignored, except `path`: what an earlier version kept there is
    | removed after the next composer install or update, or by
    | `php artisan larabug:prune`.
    |
    */
    'retry_buffer' => [
        'enabled' => env('LB_RETRY_BUFFER_ENABLED', true),
        'path' => env('LB_RETRY_BUFFER_PATH', storage_path('larabug/retry-buffer')),
        'max_events' => env('LB_RETRY_BUFFER_MAX_EVENTS', 500),
        'max_bytes' => env('LB_RETRY_BUFFER_MAX_BYTES', 5 * 1024 * 1024),
        'max_age' => env('LB_RETRY_BUFFER_MAX_AGE', 86400),
        'slow_answer' => env('LB_RETRY_BUFFER_SLOW_ANSWER', 2),
        'schedule' => env('LB_RETRY_BUFFER_SCHEDULE', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Monitoring Configuration
    |--------------------------------------------------------------------------
    |
    | Configure queue job monitoring behavior.
    |
    */
    /*
    |--------------------------------------------------------------------------
    | Request Monitoring
    |--------------------------------------------------------------------------
    |
    | Records the HTTP requests this application serves: how long each stage of
    | the framework took, how many queries and cache calls it made, and which
    | statements ran.
    |
    | On, and sampled at a tenth. Sampling is what keeps this affordable, so
    | the stream is collected without being asked and the volume is not: a
    | tenth of the requests answers the same questions about throughput and
    | latency as all of them, at a tenth of the quota.
    |
    */
    'requests' => [
        /*
        | Enable or disable request monitoring
        | Set LB_TRACK_REQUESTS=false to stop recording
        | Default: true
        */
        'track_requests' => env('LB_TRACK_REQUESTS', true),

        /*
        | The fraction of requests recorded, 0.0 to 1.0
        | The server divides by this to report real throughput, so a tenth here
        | still reports the whole picture, just from a tenth of the evidence
        | Default: 0.1
        */
        'sample_rate' => env('LB_REQUEST_SAMPLE_RATE', 0.1),

        /*
        | The rate a failed request is reconsidered at
        | A request that threw is the one worth having, so an unsampled one
        | re-rolls at this rate rather than being lost to an earlier coin toss
        | Default: 1.0 (always keep a failure)
        */
        'exception_sample_rate' => env('LB_REQUEST_EXCEPTION_SAMPLE_RATE', 1.0),

        /*
        | Paths never recorded, matched with fnmatch against the route path
        | Checked again once the route is known, so patterns can name routes
        */
        'ignore_paths' => [
            '/horizon*',
            '/telescope*',
            '/_debugbar*',
            '/up',
            '/health*',
        ],

        /*
        | How many statements are kept per request, and per command or
        | scheduled task: this caps all three
        | The query counter keeps counting past this: a request running ten
        | thousand queries is worth knowing about, and what makes it worth
        | knowing about is the number rather than the ten thousandth statement
        | A request keeps its first ones. A command or scheduled task keeps its
        | slowest and two of every statement that repeats, and says how many
        | it left out. Set to 0 to keep none
        | Default: 100
        */
        'max_queries' => env('LB_REQUEST_MAX_QUERIES', 100),

        /*
        | How many outbound HTTP calls are kept per request, and per command or
        | scheduled task
        | The outgoing counter keeps counting past this, the same as queries: a
        | request that fans out to a hundred services is worth knowing about, and
        | the number is what says so
        | Chosen the way queries are on a command or scheduled task, with a
        | call that got no response kept before any that did
        | Default: 50
        */
        'max_outgoing' => env('LB_REQUEST_MAX_OUTGOING', 50),

        /*
        | How many messages are kept per request, and per job or command: mail
        | is recorded against whichever of them sent it, and this caps all three
        | The mail counter keeps counting past this, the same as queries and
        | outgoing calls: a request that fans a newsletter out to a hundred
        | recipients is worth knowing about, and the number is what says so
        | Default: 50
        */
        'max_mail' => env('LB_REQUEST_MAX_MAIL', 50),

        /*
        | How many notifications are kept per request
        | The notification counter keeps counting past this, one entry per
        | channel, the same as mail: a request that notifies a thousand users is
        | worth knowing about, and the number is what says so
        | Default: 50
        */
        'max_notifications' => env('LB_REQUEST_MAX_NOTIFICATIONS', 50),

        /*
        | How many cache operations are kept per request, and per command or
        | scheduled task
        | The hit and miss counters keep counting past this on their own; a
        | request that touches the cache a thousand times is common, and the
        | first hundred operations are enough to read its shape
        | A command or scheduled task keeps its first ones too, and says how
        | many it left out
        | Default: 100
        */
        'max_cache_events' => env('LB_REQUEST_MAX_CACHE_EVENTS', 100),

        /*
        | How many Livewire lifecycle events are kept per request
        | The operation counter keeps counting past this, the same as queries: a
        | page that mounts four hundred components is worth knowing about, and
        | the number is what says so
        | Default: 100
        */
        'max_livewire_events' => env('LB_REQUEST_MAX_LIVEWIRE_EVENTS', 100),

        /*
        | How many records are held before they are sent
        | A web process serves one request, so this mostly matters for Octane
        | and for the console
        | Default: 20
        */
        'batch_size' => env('LB_REQUEST_BATCH_SIZE', 20),

        'max_retries' => env('LB_REQUEST_MAX_RETRIES', 2),

        /*
        | Whether the client IP and the authenticated user id are recorded
        | Both are personal data; both are useful. Neither is a query string,
        | which is never recorded at all: reset tokens and signed url
        | signatures live there
        | Default: true
        */
        'capture_ip' => env('LB_REQUEST_CAPTURE_IP', true),
        'capture_user' => env('LB_REQUEST_CAPTURE_USER', true),

        /*
        | Whether a sent message's full recipient addresses are recorded, on
        | requests, jobs and commands alike
        | Off by default: the domains a message reached are kept either way,
        | which is the diagnostic part, and the addresses are personal data with
        | no more business being stored than a query string's values. Turn this
        | on only where the recipients are yours to keep
        | Default: false
        */
        'capture_mail_recipients' => env('LB_REQUEST_CAPTURE_MAIL_RECIPIENTS', false),

        /*
        | Whether request headers are recorded
        | Headers are how you tell a browser from a crawler and a v1 client
        | from a v2 one, which is usually what a strange request turns out to
        | be. The names below are replaced with a marker rather than dropped:
        | knowing a request carried an Authorization header is worth having,
        | and knowing which token it carried is not
        | Default: true
        */
        'capture_headers' => env('LB_REQUEST_CAPTURE_HEADERS', true),

        'redact_headers' => [
            'authorization',
            'cookie',
            'set-cookie',
            'x-api-key',
            'x-csrf-token',
            'x-xsrf-token',
            'proxy-authorization',
        ],

        /*
        | Whether the request body is kept when the request failed
        | Off by default, and never on a success: a body is the most sensitive
        | thing a request carries, and it is only worth its risk on the handful
        | of requests that returned a 5xx and have to be reproduced
        | Default: false
        */
        'capture_payload_on_error' => env('LB_REQUEST_CAPTURE_PAYLOAD_ON_ERROR', false),

        /*
        | Fields replaced with a marker inside a captured body
        | Matched against the key at any depth, case-insensitively, and as a
        | substring: 'password' covers password_confirmation
        */
        'redact_fields' => [
            'password',
            'password_confirmation',
            'token',
            'secret',
            'card',
            'cvv',
            'iban',
        ],

        /*
        | Hosts the application's own outgoing calls send their trace to
        | A call to one of these carries a W3C traceparent header, so a second
        | monitored application that receives it records itself as a child of
        | this request, job or command. Empty by default, which sends it
        | nowhere: a trace id has no business reaching every payment provider,
        | mail service and webhook the application talks to, so list only the
        | applications you run yourself
        | Matched against the host alone, case insensitively and without the
        | port. 'api.example.com' is that host only; '*.example.com' is any
        | host below example.com but not example.com itself, so list both when
        | both are wanted. Nothing here is read as a regular expression
        | A traceparent the call already carries is never replaced
        | Only calls made through Laravel's Http client are reached. Guzzle used
        | directly, outside the Http facade, never sends the header
        | Environment: LB_TRACE_PROPAGATION_TARGETS=api.example.com,*.internal.example.com
        | Default: [] (sent nowhere)
        */
        'trace_propagation_targets' => array_values(array_filter(array_map('trim', explode(',', env('LB_TRACE_PROPAGATION_TARGETS', ''))))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Query plans
    |--------------------------------------------------------------------------
    |
    | Laravel does not say how many rows a statement examined, so a query that
    | scans a whole table because an index is missing looks no different from
    | one that is merely slow. With explain on, LaraBug asks the database for
    | the plan of a slow SELECT and sends a summary of it: whether it scans a
    | table, which table, how many rows the planner expects and which index it
    | used or could have used.
    |
    | Off by default, because this runs a statement of LaraBug's own against
    | your database. What it runs is plain EXPLAIN on MySQL and MariaDB, and
    | EXPLAIN (FORMAT JSON) on Postgres, with the original bindings on the
    | same connection. Never EXPLAIN ANALYZE, which would execute the query.
    |
    | It only considers a statement that was kept on a sampled request, that
    | is a single read-only SELECT (no FOR UPDATE or FOR SHARE, no write inside
    | a CTE), that took at least min_duration_ms, and that runs on mysql,
    | mariadb or pgsql. Each statement is explained at most once per interval
    | per process (under PHP-FPM, per request). That is tracked in memory, never
    | in your cache.
    |
    | The EXPLAIN runs after the response has been sent, when the request
    | record is assembled, so it never delays the query or the response. A
    | failing EXPLAIN is swallowed, and reported as a buffer error only when
    | jobs.report_buffer_errors is on. MariaDB caps it at one second with
    | SET STATEMENT max_statement_time. MySQL and Postgres run it uncapped:
    | MySQL's max_execution_time only governs SELECT statements, and Postgres
    | only scopes a statement_timeout to one statement inside a transaction,
    | where SET LOCAL would also outlive the EXPLAIN in a transaction of yours.
    |
    | The bindings are only used to run the EXPLAIN. Neither they nor the raw
    | plan are ever sent.
    |
    */
    'queries' => [
        'explain' => [
            /*
            | Enable or disable query plans
            | Default: false
            */
            'enabled' => env('LB_QUERY_EXPLAIN', false),

            /*
            | How slow a SELECT has to be before its plan is worth asking for
            | Default: 100 (milliseconds)
            */
            'min_duration_ms' => env('LB_QUERY_EXPLAIN_MIN_DURATION_MS', 100),

            /*
            | Seconds before the same statement is explained again
            | Default: 3600
            */
            'interval' => env('LB_QUERY_EXPLAIN_INTERVAL', 3600),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Livewire
    |--------------------------------------------------------------------------
    |
    | Records what the Livewire part of a request was doing: which components
    | mounted, hydrated, updated and rendered, and on a failure, which component
    | was addressed, which method it was asked to run and which properties the
    | client changed.
    |
    | Worth having because a Livewire update is otherwise unreadable. Every
    | component in the application posts to the same endpoint, so the route says
    | nothing, and the body is a snapshot blob no exception can be read against.
    |
    | On by default, and free in an application without Livewire: nothing here
    | loads a Livewire class or runs at all unless Livewire is installed.
    |
    | The lifecycle events land on the request timeline, beside the queries and
    | cache calls, so they need request monitoring switched on above. Everything
    | else lands on the exception report and does not.
    |
    */
    'livewire' => [
        /*
        | Enable or disable Livewire monitoring
        | Default: true
        */
        'track_livewire' => env('LB_TRACK_LIVEWIRE', true),

        /*
        | Whether the arguments a component method was called with are kept
        | Livewire posts them as a positional list, so they are named from the
        | method's own signature before the blacklist above runs over them: an
        | argument arrives anonymous and is scrubbed as 'password' because that
        | is what the method calls it. Turn this off to keep the method name
        | and drop its arguments entirely
        | Default: true
        */
        'capture_parameters' => env('LB_LIVEWIRE_CAPTURE_PARAMETERS', true),

        /*
        | Whether the values the client changed properties to are kept
        | Keyed by property path and filtered by the blacklist above the same
        | way. Turn this off to keep which properties changed and drop what
        | they changed to
        | Default: true
        */
        'capture_updates' => env('LB_LIVEWIRE_CAPTURE_UPDATES', true),

        /*
        | How long a single captured string may be
        | A component property holds whatever the customer typed into it, up to
        | and including a base64 upload; this is what stops one deciding how
        | large our payload is
        | Default: 255
        */
        'max_value_length' => env('LB_LIVEWIRE_MAX_VALUE_LENGTH', 255),
    ],

    /*
    |--------------------------------------------------------------------------
    | Command Monitoring
    |--------------------------------------------------------------------------
    |
    | Records the artisan commands this application runs: how long each took, the
    | code it exited with, the arguments it was given, and the queries, cache
    | calls and outgoing HTTP calls it made. A separate execution context from
    | a request, so it has its own switch.
    |
    | On, and kept whole rather than sampled: commands run at nothing like
    | request volume, and the one that failed at 3am is the one worth having.
    |
    */
    'commands' => [
        /*
        | Enable or disable command monitoring
        | Set LB_TRACK_COMMANDS=false to stop recording
        | Default: true
        */
        'track_commands' => env('LB_TRACK_COMMANDS', true),

        /*
        | Whether a command and a scheduled task carry the queries, cache calls
        | and outgoing HTTP calls they made, the way a request does
        | Set LB_TRACK_RUN_QUERIES=false to keep the runs and drop these
        | They ride on the run's own report, so this sends nothing extra, and
        | every recorded run carries them: a run is not sampled, and a nightly
        | import sampled at a tenth would show its queries one night in ten
        | What bounds them is the caps under requests above (max_queries,
        | max_cache_events, max_outgoing), which hold per run as they do per
        | request: at the defaults a run carries at most 100 statements, 100
        | cache operations and 50 outgoing calls, however long it ran, with a
        | count of what was left out of each
        | Workers, schedulers and servers are never a run, whatever the ignore
        | list below says (queue:work, queue:listen, horizon, schedule:run,
        | schedule:work, octane, reverb, pulse and the like): they do not end,
        | and what runs inside them is a job, a task or a request of its own.
        | A long running command of your own belongs in the ignore list
        | Only in a console process. A command called from a request leaves
        | its queries on the request, where they already are
        | Default: true
        */
        'track_run_queries' => env('LB_TRACK_RUN_QUERIES', true),

        /*
        | Commands never recorded, matched with fnmatch against the command name
        | The workers and schedulers that run forever or every minute would drown
        | the real commands, and this package's own commands would report on
        | themselves
        | Nothing an ignored command does is recorded either, and it does not
        | land on a command or scheduled task that called it
        */
        'ignore' => [
            'schedule:run',
            'schedule:finish',
            'schedule:work',
            'queue:work',
            'queue:listen',
            'horizon',
            'horizon:*',
            'larabug:*',
            'list',
            'tinker',
        ],

        /*
        | Arguments and options replaced with a marker before sending, matched
        | against the name at any depth, case-insensitively, as a substring
        */
        'redact' => [
            'password',
            'secret',
            'token',
            'key',
        ],

        /*
        | How many records are held before they are sent, and the retries on a
        | 5xx. A console process runs one command and exits, so the shutdown flush
        | usually sends a batch of one
        */
        'batch_size' => env('LB_COMMAND_BATCH_SIZE', 20),
        'max_retries' => env('LB_COMMAND_MAX_RETRIES', 2),
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduled Task Monitoring
    |--------------------------------------------------------------------------
    |
    | Records the scheduled tasks this application runs: whether each ran, failed
    | or was skipped, how long it took, the cron it runs on, and the queries,
    | cache calls and outgoing HTTP calls it made in the scheduler's own process
    | (commands.track_run_queries). A task the scheduler starts as a process of
    | its own, every command() and exec(), does its work there and carries them
    | on that command's record instead.
    |
    | Its own context, told apart from a standalone command run: a scheduled
    | command emits command events too, and the command listener bows out while
    | a task is in flight so the run is counted once, against the schedule.
    |
    | On. Kept whole, the same as commands.
    |
    */
    'schedule' => [
        /*
        | Enable or disable scheduled task monitoring
        | Set LB_TRACK_SCHEDULED_TASKS=false to stop recording
        | Default: true
        */
        'track_scheduled_tasks' => env('LB_TRACK_SCHEDULED_TASKS', true),

        'batch_size' => env('LB_SCHEDULED_TASK_BATCH_SIZE', 20),
        'max_retries' => env('LB_SCHEDULED_TASK_MAX_RETRIES', 2),
    ],

    'jobs' => [
        /*
        | Enable or disable queue job tracking
        | Set to false via LB_TRACK_JOBS=false to completely disable
        | Default: true (tracking enabled)
        */
        'track_jobs' => env('LB_TRACK_JOBS', true),

        /*
        |--------------------------------------------------------------------------
        | Queue Depth
        |--------------------------------------------------------------------------
        |
        | Everything above is reported by a worker touching a job, so a queue
        | whose workers have stopped sends nothing at all. So each queue is
        | measured as well: how many jobs are ready, delayed and reserved, and
        | when the oldest ready one was queued.
        |
        | Nothing is scheduled. The server asks for a sample, at most once a
        | minute per project, in its answer to anything the application sends,
        | and the process it asked measures and sends it after its request or
        | job. One small request a minute however many servers there are.
        | `php artisan larabug:queue-depth` still sends one by hand.
        |
        */
        'depth' => [
            /*
            | Enable or disable queue depth sampling
            | Set LB_QUEUE_DEPTH=false to stop the server asking for samples
            | Default: follows track_jobs
            */
            'enabled' => env('LB_QUEUE_DEPTH', env('LB_TRACK_JOBS', true)),

            /*
            | Which queues to measure, as connection:queue strings
            | Example: ['redis:default', 'redis:emails']
            | Left null the default connection's own queue is measured, along
            | with every queue Horizon supervises in this environment
            | A list replaces that discovery entirely
            | Connections that run jobs immediately (sync, null, deferred,
            | background) have no queue to measure and are skipped
            | Default: null
            */
            'queues' => null,
        ],

        /*
        |--------------------------------------------------------------------------
        | Dynamic Batching (Automatic Load-Based)
        |--------------------------------------------------------------------------
        |
        | Batching automatically activates when job dispatch rate exceeds a
        | threshold. During low traffic, events are sent immediately (no delay).
        | During high traffic, events are buffered and sent in batches.
        |
        | This provides the best of both worlds: zero delay for low traffic
        | and automatic protection during spikes.
        |
        */

        /*
        | Jobs per minute threshold to enable batching
        | When dispatch rate exceeds this, batching activates automatically
        | Default: 10 jobs/minute
        */
        'auto_batch_threshold' => env('LB_AUTO_BATCH_THRESHOLD', 10),

        /*
        | Jobs per minute threshold to disable batching
        | When rate drops below this (and cooldown passes), batching deactivates
        | Default: 5 jobs/minute
        */
        'auto_batch_disable_threshold' => env('LB_AUTO_BATCH_DISABLE', 5),

        /*
        | Cooldown period (in minutes) before disabling batching
        | After rate drops below threshold, wait this long before disabling
        | Prevents rapid enable/disable cycling
        | Default: 5 minutes
        */
        'auto_batch_cooldown' => env('LB_AUTO_BATCH_COOLDOWN', 5),

        /*
        | Number of events to buffer before auto-flushing to API
        | Higher values = fewer API calls but more memory usage
        | Recommended: 50-100 for most applications
        | Default: 50
        */
        'batch_size' => env('LB_BATCH_SIZE', 50),

        /*
        | Auto-flush interval in seconds
        | Events are sent when buffer is full OR after this many seconds
        | Ensures events aren't held indefinitely in low-traffic scenarios
        | Default: 30 seconds
        */
        'flush_interval' => env('LB_FLUSH_INTERVAL', 30),

        /*
        | Maximum retry attempts for failed API calls
        | Each retry uses exponential backoff (100ms, 200ms, 300ms). After the
        | last one the batch is dropped: nothing is kept to send later.
        | Default: 3 retries
        */
        'max_retries' => env('LB_MAX_RETRIES', 3),

        /*
        |--------------------------------------------------------------------------
        | Smart Tracking (Reduce Volume)
        |--------------------------------------------------------------------------
        |
        | Control which job lifecycle events are tracked. Most users only care
        | about failures, so consider disabling processing/completed tracking
        | for high-volume queues.
        |
        */

        /*
        | Track when jobs START processing
        | Useful for debugging stuck jobs but doubles API calls
        | Default: false (most users don't need this)
        */
        'track_processing' => env('LB_TRACK_PROCESSING', false),

        /*
        | Track when jobs COMPLETE successfully
        | Useful for metrics but high volume for busy queues
        | Consider using sample_rate instead of disabling completely
        | Default: true
        */
        'track_completed' => env('LB_TRACK_COMPLETED', true),

        /*
        | Track when jobs FAIL
        | HIGHLY RECOMMENDED - this is the main value of LaraBug
        | Default: true (always track failures)
        */
        'track_failed' => env('LB_TRACK_FAILED', true),

        /*
        |--------------------------------------------------------------------------
        | Sampling Configuration
        |--------------------------------------------------------------------------
        |
        | For high-volume queues, you may not need 100% of successful completions.
        | Sampling tracks a percentage of completed jobs while still tracking
        | ALL failures at 100%.
        |
        */

        /*
        | Sample rate for successful job completions (0.0 - 1.0)
        | 1.0 = track 100% of successful jobs (default)
        | 0.5 = track 50% of successful jobs
        | 0.1 = track 10% of successful jobs
        | 0.0 = don't track successful jobs
        |
        | Note: Failures are ALWAYS tracked at 100% regardless of this setting,
        | and so are released jobs and every attempt after a job's first. A
        | processing record is kept or dropped with its job's completion.
        */
        'sample_rate' => env('LB_SAMPLE_RATE', 1.0),

        /*
        |--------------------------------------------------------------------------
        | Queue Filtering
        |--------------------------------------------------------------------------
        */

        /*
        | Only track jobs on specific queues (empty array = all queues)
        | Example: ['high-priority', 'emails']
        | Environment: LB_ONLY_QUEUES=high-priority,emails
        */
        'only_queues' => array_filter(explode(',', env('LB_ONLY_QUEUES', ''))),

        /*
        | Ignore jobs on specific queues
        | Example: ['low-priority', 'notifications']
        | Environment: LB_IGNORE_QUEUES=low-priority,notifications
        */
        'ignore_queues' => array_filter(explode(',', env('LB_IGNORE_QUEUES', ''))),

        /*
        | Ignore specific job classes
        | Example: [\App\Jobs\UnimportantJob::class]
        */
        'ignore_jobs' => [],

        /*
        |--------------------------------------------------------------------------
        | Advanced Settings
        |--------------------------------------------------------------------------
        */

        /*
        | Maximum payload size in bytes (payloads larger will be truncated)
        */
        'max_payload_size' => env('LB_JOBS_MAX_PAYLOAD_SIZE', 10000),

        /*
        | Report SDK errors back to LaraBug (useful for debugging)
        | Default: false
        */
        'report_sdk_errors' => env('LB_REPORT_SDK_ERRORS', false),

        /*
        | Report buffer flush errors back to LaraBug (useful for debugging)
        | Covers every telemetry buffer: the records any of them had to drop
        | while a rate limit held them back are reported here too
        | Default: false
        */
        'report_buffer_errors' => env('LB_REPORT_BUFFER_ERRORS', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | CVE / Dependency vulnerability scanning
    |--------------------------------------------------------------------------
    |
    | When enabled, the package periodically scans your composer.lock against
    | LaraBug's CVE database and surfaces findings as Issues on your project.
    | Independent of error and queue tracking — you can install LaraBug just
    | for vulnerability scanning if you want.
    |
    */
    'cve' => [
        /*
        | Master toggle. On by default — set LB_CVE_ENABLED=false to opt out.
        |
        | Turning this on alone does not start scanning: the project also has to
        | have CVE scanning enabled in LaraBug. Until it does, the server answers
        | 403 and the client backs off for an hour, so leaving this on costs at
        | most one request an hour.
        |
        | Only package names, versions and a hash of the lockfile ever leave the
        | app. No source, no paths, no env values.
        */
        'enabled' => env('LB_CVE_ENABLED', true),

        /*
        | Also scan the JavaScript lockfile in the app's root, so npm advisories
        | are raised next to Composer ones. The first of package-lock.json,
        | pnpm-lock.yaml and yarn.lock is sent, dev packages included and
        | flagged as such. pnpm-lock.yaml is only read when symfony/yaml is
        | installed. Set LB_CVE_NPM=false to scan composer.lock alone.
        | Default: true
        */
        'npm' => env('LB_CVE_NPM', true),

        /*
        | How scans get triggered:
        |   'request'  after every composer install or update (package:discover
        |              runs then), and whenever the LaraBug server asks for the
        |              lockfiles in an answer, which it does once it has had none
        |              for a day. Sent after the response, never during it, and
        |              nothing is kept in your application. No scheduler needed.
        |   'both'     the same as 'request'. It used to add the scheduled scan
        |              as well, and is still the value in configs published
        |              before 4.4.1, so it no longer schedules anything.
        |   'schedule' only the scheduled `larabug:scan`, which needs
        |              schedule:run.
        | Default: request (nothing added to your schedule)
        */
        'trigger' => env('LB_CVE_TRIGGER', 'request'),

        /*
        | Also schedule `larabug:scan`, next to the request trigger, for an
        | application that wants it (one without traffic, say). The package
        | adds nothing to your schedule unless this is true or the trigger is
        | 'schedule'.
        | Default: false
        */
        'scheduled' => env('LB_CVE_SCHEDULED', false),

        /*
        | Scheduler frequency. 'daily' | 'hourly' | 'twice-daily', or a custom
        | cron expression. Only used when the scan is scheduled. Runs on every
        | server.
        */
        'schedule' => env('LB_CVE_SCHEDULE', 'daily'),

        /*
        | Deprecated: the server decides when it wants the lockfiles again.
        | Accepted and ignored.
        */
        'request_throttle_hours' => env('LB_CVE_REQUEST_THROTTLE_HOURS', 24),

        /*
        | Include `packages-dev` from composer.lock in the scan.
        | Off by default — production deps are what matters in deployed apps.
        */
        'include_dev' => env('LB_CVE_INCLUDE_DEV', false),

        /*
        | Path to composer.lock. Defaults to base_path('composer.lock').
        */
        'lock_path' => env('LB_CVE_LOCK_PATH'),

        /*
        | Environment label sent alongside the scan (matches `app.env` by default).
        */
        'environment' => env('LB_CVE_ENVIRONMENT'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Logs
    |--------------------------------------------------------------------------
    |
    | Ships application log lines to LaraBug, so the lines leading up to an
    | error are there when you open it.
    |
    | On by default. The package defines the `larabug-logs` channel and adds
    | it to your default channel itself: appended when that is a stack, or
    | wrapped together with it in a `larabug-stack` when it is a single
    | channel, so your own logging keeps writing where it did. Naming the
    | channel in your stack yourself is fine, it is never added twice.
    |
    | Logs run at far higher volume than exceptions and count against your
    | plan, so keep the level at info or above in production. Define a
    | channel called `larabug-logs` yourself if you want different settings;
    | yours wins.
    |
    */

    'logs' => [
        /*
        | Set LB_LOGS_ENABLED=false to stop shipping without touching the
        | logging config, for instance while debugging a noisy deploy.
        | Default: true
        */
        'enabled' => env('LB_LOGS_ENABLED', true),

        /*
        | Minimum severity to send, as a PSR-3 level name. Shipping 'debug'
        | from production is rarely what you want.
        */
        'level' => env('LB_LOGS_LEVEL', 'info'),

        /*
        | Lines held before a batch is sent. A request that logs fewer than
        | this sends one batch when it terminates.
        */
        'batch_size' => env('LB_LOGS_BATCH_SIZE', 50),

        /*
        | Attempts on a 5xx, after which the batch is dropped: nothing is kept
        | to send later. A batch refused with a
        | 403 or 422 is never retried and stops collection for the rest of the
        | process. A 402 pauses it until the limit lifts, and a 429 keeps the
        | batch and sends it once the rate limit window has passed.
        */
        'max_retries' => env('LB_LOGS_MAX_RETRIES', 3),

        /*
        | Ceiling on how many keys of one context or extra bag are sent. Log
        | context routinely holds whole models, and the rest is dropped with a
        | `_truncated` marker rather than shipping an object graph per line.
        */
        'max_context_keys' => env('LB_LOGS_MAX_CONTEXT_KEYS', 50),

        /*
        | Release identifier sent with every line, so a spike can be tied to a
        | deploy. A commit sha or a version tag.
        */
        'release' => env('LB_LOGS_RELEASE'),

        /*
        | PHP and Laravel deprecations. Laravel writes them to a channel of its
        | own, set by LOG_DEPRECATIONS_CHANNEL, which discards them unless the
        | application names one. LaraBug is added to that channel, next to
        | whatever the application already sends them to.
        |
        | A deprecation fires on every call, so each one is sent once per
        | interval (in seconds) per process, with the number of occurrences it
        | stands for. Counted in memory, never in your cache: under PHP-FPM a
        | request sends its own record. `cache_store` is deprecated, accepted
        | and ignored.
        */
        'deprecations' => [
            'enabled' => env('LB_LOG_DEPRECATIONS', true),
            'interval' => env('LB_LOG_DEPRECATIONS_INTERVAL', 3600),
            'cache_store' => env('LB_LOG_DEPRECATIONS_CACHE_STORE'),
        ],
    ],
];
