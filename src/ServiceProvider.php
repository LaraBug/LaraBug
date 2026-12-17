<?php

declare(strict_types=1);

namespace LaraBug;

use Throwable;
use SplObjectStorage;
use LaraBug\Http\Client;
use LaraBug\Http\AskedSends;
use LaraBug\Cve\LockfileScan;
use LaraBug\Logger\LogBuffer;
use LaraBug\Queue\JobMonitor;
use LaraBug\Requests\Sampler;
use Illuminate\Log\LogManager;
use LaraBug\Support\Leftovers;
use LaraBug\Logger\LogChannels;
use LaraBug\Mail\MailListeners;
use LaraBug\Support\Credentials;
use LaraBug\Commands\ScanCommand;
use LaraBug\Commands\TestCommand;
use LaraBug\Console\RunListeners;
use LaraBug\Queue\DispatchMacros;
use LaraBug\Commands\FlushCommand;
use LaraBug\Commands\PruneCommand;
use LaraBug\Console\CommandBuffer;
use LaraBug\Queue\JobTracePayload;
use LaraBug\Queue\QueueDepthReport;
use LaraBug\Requests\RequestBuffer;
use Illuminate\Queue\Events\Looping;
use LaraBug\Requests\PropagateTrace;
use LaraBug\Requests\QueryExplainer;
use LaraBug\Requests\RequestMonitor;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Route;
use LaraBug\Console\CommandListeners;
use LaraBug\Livewire\LivewireContext;
use LaraBug\Logger\DeprecationBuffer;
use LaraBug\Queue\JobEventSubscriber;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Queue\Events\JobFailed;
use LaraBug\Requests\RequestListeners;
use LaraBug\Commands\QueueDepthCommand;
use LaraBug\Livewire\LivewireListeners;
use Illuminate\Console\Scheduling\Event;
use LaraBug\Console\ScheduledTaskBuffer;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\WorkerStopping;
use LaraBug\Console\ScheduledTaskListeners;
use LaraBug\Http\Middleware\CaptureRequest;
use Illuminate\View\Compilers\BladeCompiler;
use LaraBug\Support\ResetsBetweenExecutions;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;

class ServiceProvider extends BaseServiceProvider
{
    /** Handlers that already carry our reportable callback. */
    protected SplObjectStorage $handlersRegistered;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/larabug.php', 'larabug');

        $this->app->singleton(Client::class, fn (): Client => $this->makeClient());

        $this->app->singleton('larabug', fn ($app): LaraBug => new LaraBug($app[Client::class]));

        // Only with keys to send with: an application that has none would
        // otherwise pass every log line it writes through a handler whose
        // batches are all refused.
        if ($this->hasCredentials()) {
            $channels = new LogChannels($this->app['config']);

            $channels->addToTheApplicationsStack();
            $channels->addToTheDeprecationsChannel();
        }

        if ($this->app['log'] instanceof LogManager) {
            LogChannels::extend($this->app['log']);
        }

        $this->registerBuffers();

        $this->registerRequestMonitoring();

        // One per process, shared by the job and command listeners that open
        // executions on it. The request is only handed over when one is being
        // recorded, so mail sent outside every job and command of a worker is
        // dropped rather than collected into a record nobody sends.
        $this->app->singleton(MailListeners::class, fn ($app): MailListeners => new MailListeners(
            $this->tracksRequests() ? $app->make(RequestMonitor::class) : null
        ));

        // One per process, shared by the command and scheduled task listeners
        // that open runs on it, so the innermost run is the one that records.
        $this->app->singleton(RunListeners::class, fn (): RunListeners => new RunListeners($this->recordsRunChildren()));

        // Scoped rather than singleton: under Octane a worker serves one
        // request after another in the same process, and a component addressed
        // by one request must not still be attached to the next one's
        // exception report.
        $this->app->scoped(LivewireContext::class);

        // Deprecated and without effect, but an application calling ->track()
        // on a dispatch must not start failing on a missing method.
        DispatchMacros::register();
    }

    public function boot(): void
    {
        if (function_exists('config_path')) {
            $this->publishes([
                __DIR__.'/../config/larabug.php' => config_path('larabug.php'),
            ]);
        }

        // Everything in here runs on every request, before the application has
        // done anything, so nothing is resolved for a request that may never
        // use it: the views and the Blade directive wait for a view to be
        // rendered, the scheduled CVE scan (when opted into) for the schedule
        // to be asked for.
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'larabug');

        if (class_exists(AliasLoader::class)) {
            AliasLoader::getInstance()->alias('LaraBug', Facade::class);
        }

        $this->commands([
            TestCommand::class,
            ScanCommand::class,
            QueueDepthCommand::class,
            PruneCommand::class,
            FlushCommand::class,
        ]);

        $this->mapLaraBugApiRoutes();

        $this->callAfterResolving('blade.compiler', function (BladeCompiler $blade): void {
            $blade->include('larabug::larabug-js-client', 'larabugJavaScriptClient');
        });

        (new LogChannels($this->app['config']))->define();

        // Report exceptions without every application having to wire LaraBug
        // into its own exception handler, which is silently forgotten often
        // enough that an application looks healthy while reporting nothing.
        // Registered with or without keys: handle() checks them per exception.
        if (config('larabug.register_exception_handler', true)) {
            $this->registerExceptionHandler();
        }

        // Cleans up after earlier versions whatever the keys say. The lockfile
        // scan it starts sends nothing without them.
        $this->registerInstallHooks();

        // Nothing is collected without keys to send it with. A provider that
        // sets them from somewhere of its own during boot is honoured once
        // every provider has booted.
        if ($this->hasCredentials()) {
            $this->registerCollectors();

            return;
        }

        $this->app->booted(function (): void {
            if ($this->hasCredentials()) {
                $this->registerCollectors();
            }
        });
    }

    /**
     * Whether there are keys to send with.
     */
    protected function hasCredentials(): bool
    {
        return Credentials::fromConfig($this->app['config'])->isComplete();
    }

    /**
     * Everything that listens to the application and sends what it heard.
     */
    protected function registerCollectors(): void
    {
        // Send whatever is still buffered at the end of the request. Without
        // this a request that logs less than one batch ships nothing, which is
        // most requests. Monolog's own close() covers the CLI case.
        $this->app->terminating(function (): void {
            if ($this->app->resolved(DeprecationBuffer::class)) {
                $this->app[DeprecationBuffer::class]->terminate();
            }

            if ($this->app->resolved(LogBuffer::class)) {
                $this->app[LogBuffer::class]->flush();
            }
        });

        $this->app['events']->subscribe(ResetsBetweenExecutions::class);

        $this->registerRequestListeners();

        // The other half of the traceparent CaptureRequest reads: the
        // application's own calls carry this execution's trace, to the hosts
        // it was told to send it to. Not gated on request monitoring, because
        // a job or a command calling another application is a parent too.
        $this->callAfterResolving(HttpFactory::class, function (HttpFactory $factory): void {
            $factory->globalRequestMiddleware(new PropagateTrace());
        });

        $this->registerDeprecationFlushes();

        $this->registerRepeatFlushes();

        $this->registerLivewireListeners();

        $this->registerJobListeners();

        $this->registerConsoleListeners();

        $this->registerAskedSends();

        $this->registerCveScan();
    }

    protected function registerBuffers(): void
    {
        // Log shipping buffer. Bound lazily, so an app that never logs to the
        // channel never builds one, and switched off without keys to send with.
        $this->app->singleton(LogBuffer::class, function ($app): LogBuffer {
            $config = $app['config']->get('larabug', []);

            if (! $this->hasCredentials()) {
                $config['logs']['enabled'] = false;
            }

            return new LogBuffer($app[Client::class], $config);
        });

        $this->app->singleton(DeprecationBuffer::class, fn ($app): DeprecationBuffer => new DeprecationBuffer(
            $app[LogBuffer::class],
            (int) $app['config']->get('larabug.logs.deprecations.interval', 3600),
        ));

        $this->app->singleton(RequestBuffer::class, fn ($app): RequestBuffer => new RequestBuffer(
            $app->make(Client::class),
            $app['config']->get('larabug', []),
        ));

        $this->app->singleton(CommandBuffer::class, fn ($app): CommandBuffer => new CommandBuffer(
            $app->make(Client::class),
            $app['config']->get('larabug', []),
        ));

        $this->app->singleton(ScheduledTaskBuffer::class, fn ($app): ScheduledTaskBuffer => new ScheduledTaskBuffer(
            $app->make(Client::class),
            $app['config']->get('larabug', []),
        ));

        // Always bound; only built when job tracking first touches it.
        $this->app->singleton(JobMonitor::class, fn ($app): JobMonitor => new JobMonitor(
            $app[Client::class],
            $app['config']->get('larabug', []),
        ));
    }

    /**
     * One of each per execution: the monitor holds the state of the request
     * being served, the sampler holds the decision made about it, and the
     * buffer outlives both to flush on shutdown.
     */
    protected function registerRequestMonitoring(): void
    {
        $this->app->singleton(RequestMonitor::class);
        $this->app->singleton(Sampler::class);

        // One per monitor, since it hooks the monitor's flush, and it keeps the
        // statements it explained for as long as the process lives.
        $this->app->singleton(QueryExplainer::class);
    }

    /**
     * Pushed rather than prepended: the stage either side of this middleware
     * is meant to be the application's own stack, and running first would
     * fold every other middleware into the action.
     */
    protected function registerRequestListeners(): void
    {
        if (! $this->tracksRequests()) {
            return;
        }

        try {
            $this->app->make(Kernel::class)->pushMiddleware(CaptureRequest::class);

            $this->app['events']->subscribe(RequestListeners::class);
        } catch (Throwable) {
            // An application with no HTTP kernel, or one that resolves it
            // differently, simply does not get request monitoring.
        }
    }

    protected function registerJobListeners(): void
    {
        if (! config('larabug.jobs.track_jobs', true)) {
            return;
        }

        $this->app['events']->subscribe(JobEventSubscriber::class);

        // A job is processed by another process long after the execution that
        // dispatched it has ended, so the trace it came out of is written into
        // the job's payload while that execution is still up.
        JobTracePayload::register();
    }

    protected function registerConsoleListeners(): void
    {
        // The inverse of request monitoring: a command runs in the console, so
        // this is not gated behind runningInConsole.
        if (config('larabug.commands.track_commands', true)) {
            $this->app['events']->subscribe(CommandListeners::class);
        }

        // Mail, recorded against whichever of those executions sent it. Once,
        // whichever of them is on: a request running a sync job and a command
        // running a worker both need it, and the innermost execution is the
        // one that gets the message.
        if ($this->tracksRequests() || config('larabug.jobs.track_jobs', true) || config('larabug.commands.track_commands', true)) {
            $this->app['events']->subscribe(MailListeners::class);
        }

        if (config('larabug.schedule.track_scheduled_tasks', true)) {
            $this->app['events']->subscribe(ScheduledTaskListeners::class);
        }

        // The queries, cache calls and outgoing calls of a command or a
        // scheduled task, recorded against the run that made them. Once,
        // whichever of the two is on.
        if ($this->recordsRunChildren()) {
            $this->app['events']->subscribe(RunListeners::class);
        }
    }

    /**
     * Send what the server asked for in its answers (the lockfiles it wants, a
     * queue depth sample) once the work under way is done: after a request,
     * a command, or a job in a worker. AskedSends falls back to the end of
     * the process. A job in a request waits for the request: it runs while
     * the visitor waits.
     */
    protected function registerAskedSends(): void
    {
        $send = function (): void {
            if (AskedSends::hasPending()) {
                AskedSends::sendPending();
            }
        };

        $this->app->terminating($send);

        if ($this->app->runningInConsole()) {
            $this->app['events']->listen([JobProcessed::class, JobFailed::class, Looping::class, WorkerStopping::class], $send);
        }
    }

    /**
     * What runs after every composer install or update.
     */
    protected function registerInstallHooks(): void
    {
        // After every composer install or update, which runs package:discover:
        // what earlier versions left in the application is removed, and the
        // lockfiles go to the CVE scan, so a deploy that changes a dependency
        // is scanned without a scheduler. Neither fails the install.
        if ($this->app->runningInConsole()) {
            $this->app['events']->listen(CommandFinished::class, function (CommandFinished $event) {
                if ($event->command !== 'package:discover') {
                    return;
                }

                // A build may have no queue broker to reach, so this process is
                // never asked for a queue depth sample.
                QueueDepthReport::skipInThisProcess();

                Leftovers::prune();

                try {
                    LockfileScan::afterInstall($this->app->make(Client::class));
                } catch (Throwable) {
                    //
                }
            });
        }
    }

    /**
     * The CVE scan from the scheduler. See LockfileScan for the rest.
     */
    protected function registerCveScan(): void
    {
        // Only when the application asked for it in so many words: the
        // `schedule` trigger, or `scheduled`. Neither is ever a default, and a
        // config published before 4.4.1 has neither, so `both` there (the old
        // default) no longer schedules. The default, `request`, is
        // LockfileScan: after every composer install or update, and when the
        // server asks for the lockfiles in an answer. Not onOneServer, whose
        // mutex lives in the application's cache: the server skips a scan
        // whose lockfile it already has.
        if ($this->schedulesTheCveScan()) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $this->applyCadence(
                    $schedule->command('larabug:scan'),
                    config('larabug.cve.schedule', 'daily')
                );
            });
        }
    }

    protected function schedulesTheCveScan(): bool
    {
        if (! config('larabug.cve.enabled', false)) {
            return false;
        }

        if (strtolower((string) config('larabug.cve.trigger', 'request')) === 'schedule') {
            return true;
        }

        return filter_var(config('larabug.cve.scheduled', false), FILTER_VALIDATE_BOOL);
    }

    /**
     * Whether this execution is a request being recorded. A console process
     * never is, however the config reads: nothing would ever flush it.
     */
    protected function tracksRequests(): bool
    {
        return config('larabug.requests.track_requests', true) && ! $this->app->runningInConsole();
    }

    /**
     * Whether a command or a scheduled task carries the queries, cache calls
     * and outgoing calls it made. Only in a console process: in a request the
     * request record already carries all three, so a command a controller
     * calls adds nothing to them, and a web worker never listens for them a
     * second time.
     */
    protected function recordsRunChildren(): bool
    {
        if (! $this->app->runningInConsole()) {
            return false;
        }

        if (! config('larabug.commands.track_run_queries', true)) {
            return false;
        }

        return config('larabug.commands.track_commands', true) || config('larabug.schedule.track_scheduled_tasks', true);
    }

    /**
     * A queue worker never terminates the application, so what has been
     * coalesced is sent from its loop, and all of it once it stops. A worker
     * killing itself over a timed out job skips the shutdown function.
     */
    protected function registerDeprecationFlushes(): void
    {
        if (! config('larabug.logs.deprecations.enabled', true)) {
            return;
        }

        $this->app['events']->listen(Looping::class, function (): void {
            if ($this->app->resolved(DeprecationBuffer::class)) {
                $this->app[DeprecationBuffer::class]->flushIfDue();
            }
        });

        $this->app['events']->listen(WorkerStopping::class, function (): void {
            if ($this->app->resolved(DeprecationBuffer::class)) {
                $this->app[DeprecationBuffer::class]->flush();
            }
        });
    }

    /**
     * Send the repeats of an exception the sleep window held back: all of them
     * once the process is done with them, and in a process that outlives its
     * requests and jobs only those whose window has passed, so the rest keep
     * rolling up. Each listener costs a static check when nothing is held. A
     * process that ends without any of these, a fatal error for one, sends
     * them from the shutdown function the first repeat held back registers.
     */
    protected function registerRepeatFlushes(): void
    {
        $flush = function (bool $onlyOnesPastTheirWindow) {
            if (LaraBug::hasHeldBackRepeats() && $this->app->resolved('larabug')) {
                $this->app['larabug']->flushHeldBackRepeats($onlyOnesPastTheirWindow);
            }
        };

        $this->app->terminating(fn () => $flush($this->processOutlivesTheRequest()));

        $this->app['events']->listen([JobProcessed::class, JobFailed::class, Looping::class], fn () => $flush(true));
        $this->app['events']->listen(WorkerStopping::class, fn () => $flush(false));
    }

    /**
     * Under Octane one process serves many requests. Under PHP-FPM, and for a
     * command, the process is done with its memory once the request or the
     * command ends.
     */
    protected function processOutlivesTheRequest(): bool
    {
        return (bool) ($_SERVER['LARAVEL_OCTANE'] ?? $_ENV['LARAVEL_OCTANE'] ?? getenv('LARAVEL_OCTANE'));
    }

    /**
     * Listen to Livewire's lifecycle, in the applications that have Livewire.
     *
     * Livewire is not a dependency of this package and most applications using
     * it do not have it installed. Nothing below loads a Livewire class, calls
     * a Livewire method or costs anything at all when it is absent: the
     * container is asked whether the manager is bound, which is the same
     * question Livewire's own optional integrations ask.
     */
    protected function registerLivewireListeners(): void
    {
        if (! config('larabug.livewire.track_livewire', true)) {
            return;
        }

        if (! $this->app->bound('livewire')) {
            return;
        }

        try {
            $this->app->make(LivewireListeners::class)->subscribe($this->app->make('livewire'));
        } catch (Throwable) {
            // An application whose 'livewire' binding is something else
            // entirely simply does not get component monitoring.
        }
    }

    protected function applyCadence(Event $event, string $cadence): void
    {
        match (strtolower($cadence)) {
            'hourly' => $event->hourly(),
            'twice-daily', 'twicedaily' => $event->twiceDaily(),
            'daily' => $event->daily(),
            default => $event->cron($cadence),
        };
    }

    /**
     * Report every reported exception to LaraBug.
     */
    protected function registerExceptionHandler(): void
    {
        $this->handlersRegistered = new SplObjectStorage();

        $this->callAfterResolving(ExceptionHandler::class, function ($handler): void {
            // A handler that does not extend Laravel's own has no reportable(),
            // in which case the application keeps calling handle() itself.
            if (! method_exists($handler, 'reportable')) {
                return;
            }

            // Resolving the handler more than once is normal, Collision wraps it
            // for one. Without this guard every resolution adds another callback
            // and one exception is reported once per resolution.
            // Array access, because PHP 8.5 deprecates contains() and attach().
            if (isset($this->handlersRegistered[$handler])) {
                return;
            }

            $this->handlersRegistered[$handler] = true;

            $handler->reportable(function (Throwable $exception): void {
                // Deliberately not returning handle()'s value. A reportable
                // callback that returns false stops the exception reaching the
                // application's own logging, and handle() returns false for
                // everything it skips. The one way in that is sampled, by
                // `exceptions.sample_rate`: what the application reports
                // itself through handle() is always sent. An instance of the
                // application's own bound as `larabug` is handed it as before.
                $laraBug = $this->app['larabug'];

                method_exists($laraBug, 'handleReported')
                    ? $laraBug->handleReported($exception)
                    : $laraBug->handle($exception);
            });
        });
    }

    /**
     * The client, with the keys from the DSN when there is a valid one. The
     * DSN wins over the individual keys, and is written back over them so
     * everything that reads the config reads the same keys.
     */
    protected function makeClient(): Client
    {
        $credentials = Credentials::fromConfig($this->app['config']);

        if ($credentials->server !== null) {
            config([
                'larabug.login_key' => $credentials->loginKey,
                'larabug.project_key' => $credentials->projectKey,
                'larabug.server' => $credentials->server,
            ]);
        }

        return new Client($credentials->loginKey, $credentials->projectKey);
    }

    protected function mapLaraBugApiRoutes(): void
    {
        // The route cache already holds these, and replaces whatever is
        // registered here once the application has booted.
        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            return;
        }

        // Anyone can reach this endpoint: the bundled client posts to it from
        // the browser of every visitor, before anybody is logged in. The
        // server limits what it takes per account, and LB_REPORT_THROTTLE adds
        // Laravel's throttle in front of it. That keeps its counters in the
        // application's cache, so it is the application's choice and off by
        // default. The `web` group is deliberately not here, since its CSRF
        // check would reject the very client that posts these reports.
        $throttle = config('larabug.report_throttle');

        Route::group(
            [
                'namespace' => '\LaraBug\Http\Controllers',
                'prefix' => 'larabug-api',
                'middleware' => $throttle ? ["throttle:{$throttle}"] : [],
            ],
            function ($router) {
                require __DIR__ . '/../routes/api.php';
            }
        );
    }
}
