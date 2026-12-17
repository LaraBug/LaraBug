<?php

declare(strict_types=1);

namespace LaraBug;

use Throwable;
use SplObjectStorage;
use LaraBug\Http\Client;
use LaraBug\Http\RetryBuffer;
use LaraBug\Logger\LogBuffer;
use LaraBug\Queue\JobMonitor;
use LaraBug\Requests\Sampler;
use Illuminate\Log\LogManager;
use LaraBug\Cve\RequestTrigger;
use LaraBug\Logger\LogChannels;
use LaraBug\Mail\MailListeners;
use Illuminate\Cache\Repository;
use LaraBug\Support\Credentials;
use LaraBug\Commands\ScanCommand;
use LaraBug\Commands\TestCommand;
use LaraBug\Console\RunListeners;
use LaraBug\Queue\DispatchMacros;
use LaraBug\Commands\FlushCommand;
use LaraBug\Console\CommandBuffer;
use LaraBug\Cve\InstalledPackages;
use LaraBug\Queue\JobTracePayload;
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
use LaraBug\Requests\RequestListeners;
use LaraBug\Commands\QueueDepthCommand;
use LaraBug\Livewire\LivewireListeners;
use Illuminate\Console\Scheduling\Event;
use LaraBug\Console\ScheduledTaskBuffer;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\WorkerStopping;
use LaraBug\Console\ScheduledTaskListeners;
use LaraBug\Http\Middleware\CaptureRequest;
use Illuminate\View\Compilers\BladeCompiler;
use LaraBug\Support\ResetsBetweenExecutions;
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
        // rendered, the scheduled commands for the schedule to be asked for.
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'larabug');

        if (class_exists(AliasLoader::class)) {
            AliasLoader::getInstance()->alias('LaraBug', Facade::class);
        }

        $this->commands([
            TestCommand::class,
            ScanCommand::class,
            QueueDepthCommand::class,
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

        $this->registerLivewireListeners();

        $this->registerJobListeners();

        $this->registerConsoleListeners();

        $this->registerScheduledCommands();

        $this->registerCveScan();

        $this->registerInstalledPackages();
    }

    /**
     * Send the installed packages when the server asked for them, once the
     * work under way is done: after a request, or between two jobs. A command
     * sends them when its process ends.
     */
    protected function registerInstalledPackages(): void
    {
        if (! config('larabug.cve.enabled', true)) {
            return;
        }

        $send = function (): void {
            if (InstalledPackages::requested()) {
                InstalledPackages::sendIfRequested($this->app->make(Client::class));
            }
        };

        $this->app->terminating($send);

        $this->app['events']->listen(Looping::class, $send);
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
            $this->deprecationCache(),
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
     * The commands the scheduler runs for this package, added once the
     * schedule is asked for.
     */
    protected function registerScheduledCommands(): void
    {
        // A queue whose workers have stopped is one no worker reports on, so its
        // depth is read from the scheduler instead. On one server, because the
        // queues are shared and one sample a minute says all there is to say.
        // Released after five minutes rather than a day, so a sampler that died
        // holding the lock does not stop sampling until tomorrow.
        if (config('larabug.jobs.depth.enabled', true)) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule
                    ->command('larabug:queue-depth')
                    ->everyMinute()
                    ->withoutOverlapping(5)
                    ->onOneServer();
            });
        }

        // Events kept while the server could not take them go out again on the
        // next send that succeeds, and from here for an application that has
        // nothing else to send. Checked before the scheduler starts a process,
        // so an empty buffer costs nothing. On every server, not one: each one
        // keeps its own buffer on its own disk. Not withoutOverlapping either,
        // since that mutex is shared between servers through the cache. The
        // buffer's own lock keeps two flushes on one server apart.
        if (config('larabug.retry_buffer.enabled', true) && config('larabug.retry_buffer.schedule', true)) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule
                    ->command('larabug:flush')
                    ->everyMinute()
                    ->when(fn () => RetryBuffer::fromConfig()?->hasEntries() ?? false);
            });
        }
    }

    /**
     * The CVE scan, from the scheduler, after a request, or both.
     */
    protected function registerCveScan(): void
    {
        if (config('larabug.cve.enabled', false)) {
            $trigger = strtolower((string) config('larabug.cve.trigger', 'both'));

            // Scheduler trigger: safety net for apps without inbound traffic.
            if (in_array($trigger, ['schedule', 'both'], true)) {
                $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                    $cadence = config('larabug.cve.schedule', 'daily');

                    $event = $schedule->command('larabug:scan')
                        ->withoutOverlapping()
                        ->onOneServer();

                    $this->applyCadence($event, $cadence);
                });
            }

            // Request-piggyback trigger: fires after the response is sent.
            // Detects lockfile changes ~immediately and works without cron.
            if (in_array($trigger, ['request', 'both'], true) && ! $this->app->runningInConsole()) {
                $this->app->terminating(function () {
                    try {
                        $this->app->make(RequestTrigger::class)->maybeTrigger();
                    } catch (Throwable) {
                        // Never let CVE scanning break the user's app.
                    }
                });
            }
        }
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
                // everything it skips.
                $this->app['larabug']->handle($exception);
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

    /**
     * The cache deprecations are coalesced through between processes, none
     * when the store is not shared between them: an `array` store lives and
     * dies with its process, and a `null` store never keeps anything.
     *
     * Without the store's events, so a deprecation's bookkeeping never shows
     * up as a cache call on the request it happened in.
     */
    protected function deprecationCache(): ?Repository
    {
        $config = $this->app['config'];

        $store = $config->get('larabug.logs.deprecations.cache_store') ?? $config->get('cache.default');

        if (! in_array($config->get("cache.stores.{$store}.driver"), ['array', 'null', null], true)) {
            try {
                return new Repository($this->app['cache']->store($store)->getStore());
            } catch (Throwable) {
                // A store that cannot be built leaves each process counting for itself.
            }
        }

        return null;
    }

    protected function mapLaraBugApiRoutes(): void
    {
        // The route cache already holds these, and replaces whatever is
        // registered here once the application has booted.
        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            return;
        }

        Route::group(
            [
                'namespace' => '\LaraBug\Http\Controllers',
                'prefix' => 'larabug-api',
                // Anyone can reach this endpoint: the bundled client posts to
                // it from the browser of every visitor, before anybody is
                // logged in. A limit is the only thing between a broken asset,
                // or someone with curl, and the project's whole quota. The
                // `web` group is deliberately not here, since its CSRF check
                // would reject the very client that posts these reports.
                'middleware' => ['throttle:' . config('larabug.report_throttle', '60,1')],
            ],
            function ($router) {
                require __DIR__ . '/../routes/api.php';
            }
        );
    }
}
