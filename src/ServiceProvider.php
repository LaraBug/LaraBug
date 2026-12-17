<?php

namespace LaraBug;

use LaraBug\Queue\DispatchMacros;
use Monolog\Logger;
use LaraBug\Commands\ScanCommand;
use LaraBug\Commands\TestCommand;
use LaraBug\Commands\PruneCommand;
use LaraBug\Cve\LockfileSender;
use LaraBug\Support\LeftoverCleaner;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;
use Throwable;

class ServiceProvider extends BaseServiceProvider
{
    /**
     * Bootstrap the application events.
     */
    public function boot()
    {
        // Publish configuration file
        if (function_exists('config_path')) {
            $this->publishes([
                __DIR__ . '/../config/larabug.php' => config_path('larabug.php'),
            ]);
        }

        // Register views
        $this->app['view']->addNamespace('larabug', __DIR__ . '/../resources/views');

        // Register facade
        if (class_exists(\Illuminate\Foundation\AliasLoader::class)) {
            $loader = \Illuminate\Foundation\AliasLoader::getInstance();
            $loader->alias('LaraBug', 'LaraBug\Facade');
        }

        // Register commands
        $this->commands([
            TestCommand::class,
            ScanCommand::class,
            PruneCommand::class,
        ]);

        // Map any routes
        $this->mapLaraBugApiRoutes();

        // Create an alias to the larabug-js-client.blade.php include
        Blade::include('larabug::larabug-js-client', 'larabugJavaScriptClient');

        // Report exceptions without every application having to wire LaraBug
        // into its own exception handler, which is silently forgotten often
        // enough that an application looks healthy while reporting nothing.
        if (config('larabug.register_exception_handler', true)) {
            $this->registerExceptionHandler();
        }

        // Register queue monitoring events
        if (config('larabug.jobs.track_jobs', true)) {
            $this->app['events']->subscribe(\LaraBug\Queue\JobEventSubscriber::class);
        }

        // Composer runs package:discover after every install and update. That
        // is when what earlier 3.x versions left in the application's cache is
        // cleared, and when composer.lock has just changed, so it is sent for a
        // CVE scan (with the request or both trigger). Never during a request.
        $this->app['events']->listen(CommandFinished::class, function ($event) {
            if ($event->command !== 'package:discover') {
                return;
            }

            try {
                $this->app->make(LeftoverCleaner::class)->clean();
            } catch (Throwable $e) {
                // Never let cleaning up break a composer install.
            }

            try {
                $this->app->make(LockfileSender::class)->sendAfterInstall($this->app->make(\LaraBug\Http\Client::class));
            } catch (Throwable $e) {
                // Nor sending the lockfile.
            }
        });

        // The scheduled CVE scan, only for an application that chose it: the
        // schedule trigger, which was never the default, or cve.scheduled. Not
        // both, the default up to 3.9.0, which published configs still carry.
        // It takes no withoutOverlapping() or onOneServer(), since both keep
        // their mutex in the application's cache. A scan of an unchanged
        // composer.lock is answered as skipped.
        if (config('larabug.cve.enabled', false) && $this->scheduledScanWanted()) {
            $this->app->booted(function () {
                $schedule = $this->app->make(Schedule::class);

                $this->applyCadence($schedule->command('larabug:scan'), config('larabug.cve.schedule', 'daily'));
            });
        }
    }

    protected function scheduledScanWanted(): bool
    {
        if (strtolower((string) config('larabug.cve.trigger', 'request')) === 'schedule') {
            return true;
        }

        // A published config from before 3.9.1 has no such key.
        return filter_var(config('larabug.cve.scheduled', false), FILTER_VALIDATE_BOOLEAN);
    }

    protected function applyCadence($event, string $cadence): void
    {
        // switch, not match: this package still supports PHP 7.4, where a match
        // expression is a parse error. The provider loads in every test, so it
        // would take the whole suite down rather than just this path.
        switch (strtolower($cadence)) {
            case 'hourly':
                $event->hourly();
                break;
            case 'twice-daily':
            case 'twicedaily':
                $event->twiceDaily();
                break;
            case 'daily':
                $event->daily();
                break;
            default:
                $event->cron($cadence);
        }
    }

    /**
     * Handlers that already carry our reportable callback.
     *
     * @var \SplObjectStorage
     */
    protected $handlersRegistered;

    /**
     * Report every reported exception to LaraBug.
     */
    protected function registerExceptionHandler(): void
    {
        $this->handlersRegistered = new \SplObjectStorage();

        $register = function ($handler) {
            // A handler that does not extend Laravel's own has no reportable(),
            // in which case the application keeps calling handle() itself.
            if (! method_exists($handler, 'reportable')) {
                return;
            }

            // Resolving the handler more than once is normal, Collision wraps it
            // for one. Without this guard every resolution adds another callback
            // and one exception is reported once per resolution.
            if ($this->handlersRegistered->contains($handler)) {
                return;
            }

            $this->handlersRegistered->attach($handler);

            $handler->reportable(function (Throwable $exception) {
                // Deliberately not returning handle()'s value. A reportable
                // callback that returns false stops the exception reaching the
                // application's own logging, and handle() returns false for
                // everything it skips.
                $this->app['larabug']->handle($exception);
            });
        };

        // What callAfterResolving() does, which Laravel only has from 6.10 on.
        $this->app->afterResolving(ExceptionHandler::class, $register);

        if ($this->app->resolved(ExceptionHandler::class)) {
            $register($this->app->make(ExceptionHandler::class));
        }
    }

    /**
     * Register the service provider.
     */
    public function register()
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/larabug.php', 'larabug');

        // Register the HTTP Client as a singleton
        $this->app->singleton(\LaraBug\Http\Client::class, function ($app) {
            // Check if DSN is configured and valid
            $dsn = config('larabug.dsn');
            
            if ($dsn && is_string($dsn) && trim($dsn) !== '' && \LaraBug\Support\Dsn::isValid($dsn)) {
                try {
                    $parsed = \LaraBug\Support\Dsn::make($dsn);

                    // Override config values with DSN values
                    config(['larabug.login_key' => $parsed->getLoginKey()]);
                    config(['larabug.project_key' => $parsed->getProjectKey()]);
                    config(['larabug.server' => $parsed->getServer()]);

                    return new \LaraBug\Http\Client(
                        $parsed->getLoginKey(),
                        $parsed->getProjectKey()
                    );
                } catch (\InvalidArgumentException $e) {
                    // DSN parsing failed, fall back to individual config keys
                }
            }

            // Fallback to individual config keys
            return new \LaraBug\Http\Client(
                config('larabug.login_key', 'login_key'),
                config('larabug.project_key', 'project_key')
            );
        });

        // Register the main LaraBug instance
        $this->app->singleton('larabug', function ($app) {
            return new LaraBug($app[\LaraBug\Http\Client::class]);
        });

        if ($this->app['log'] instanceof \Illuminate\Log\LogManager) {
            $this->app['log']->extend('larabug', function ($app, $config) {
                $handler = new \LaraBug\Logger\LaraBugHandler(
                    $app['larabug']
                );

                return new Logger('larabug', [$handler]);
            });
        }

        // Register queue monitoring singleton (always, will be lazy loaded)
        $this->app->singleton(\LaraBug\Queue\JobMonitor::class, function ($app) {
            return new \LaraBug\Queue\JobMonitor(
                $app[\LaraBug\Http\Client::class],
                $app['config']->get('larabug', [])
            );
        });

        // Only register macros if supported (Laravel < 11)
        if (method_exists(\Illuminate\Foundation\Bus\PendingDispatch::class, 'macro')) {
            DispatchMacros::register();
        }
    }

    protected function mapLaraBugApiRoutes()
    {
        Route::group(
            [
                'namespace' => '\LaraBug\Http\Controllers',
                'prefix' => 'larabug-api',
                'middleware' => 'throttle:60,1'
            ],
            function ($router) {
                require __DIR__ . '/../routes/api.php';
            }
        );
    }
}
