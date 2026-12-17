<?php

declare(strict_types=1);

namespace LaraBug\Logger;

use Monolog\Logger;
use Illuminate\Log\LogManager;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;

/**
 * The log channels this package adds, and where it puts them in the
 * application's own logging config.
 *
 * @internal
 */
final class LogChannels
{
    public function __construct(
        private readonly Repository $config,
    ) {
    }

    /**
     * The drivers behind the channels. Registered whatever else is switched
     * off: a stack that names one of our channels must keep resolving.
     */
    public static function extend(LogManager $log): void
    {
        // A closure rather than a method: the log manager binds the drivers
        // below to itself, so $this inside them would not be this class. Not
        // static either, since Laravel 11 and 12 bind them with bindTo($this),
        // which a static closure refuses.
        $handlerConfig = static fn (Application $app): array => [
            'logs' => $app['config']->get('larabug.logs', []),
            'environment' => $app['config']->get('app.env', ''),
            'release' => $app['config']->get('larabug.logs.release') ?? '',
        ];

        $log->extend('larabug', fn (Application $app, array $config): Logger => new Logger('larabug', [
            new LaraBugHandler($app['larabug']),
        ]));

        $log->extend('larabug-logs', fn (Application $app, array $config): Logger => new Logger('larabug-logs', [
            new LaraBugLogHandler(
                $app[LogBuffer::class],
                $handlerConfig($app),
                // The channel's own level wins, so a stack can ship warnings
                // to us while writing everything to disk.
                Logger::toMonologLevel($config['level'] ?? $app['config']->get('larabug.logs.level') ?? 'info'),
            ),
        ]));

        $log->extend('larabug-deprecations', fn (Application $app, array $config): Logger => new Logger('deprecations', [
            new LaraBugDeprecationHandler(
                $app[LogBuffer::class],
                $app[DeprecationBuffer::class],
                $handlerConfig($app),
                Logger::toMonologLevel($config['level'] ?? 'debug'),
            ),
        ]));
    }

    /**
     * Define the channels, so an application only has to name them in its
     * stack and never copies a block into config/logging.php. An application
     * that defines one itself keeps its own: theirs wins.
     */
    public function define(): void
    {
        if (! $this->config->get('logging.channels.larabug-logs')) {
            $this->config->set('logging.channels.larabug-logs', [
                'driver' => 'larabug-logs',
                'level' => $this->config->get('larabug.logs.level', 'info'),
            ]);
        }

        // Every deprecation Laravel hands over is taken, whatever logs.level
        // says: Laravel writes them all as warnings, and they have an opt-out
        // of their own.
        if (! $this->config->get('logging.channels.larabug-deprecations')) {
            $this->config->set('logging.channels.larabug-deprecations', [
                'driver' => 'larabug-deprecations',
                'level' => 'debug',
            ]);
        }
    }

    /**
     * Put our log channel into the stack the application actually logs through.
     *
     * Defining the channel is not the same as using it. Until this existed the
     * opt-in was an edit to the host's logging config, usually
     * `LOG_STACK=single,larabug-logs`, so `logs.enabled` could be true while
     * nothing whatsoever was shipped. Every installation that never read that
     * far had logs off and no way to tell.
     *
     * Called from the provider's `register()` rather than `boot()`: the config
     * is already loaded there, and the log manager resolves and caches a
     * channel the first time something writes to it. A provider that logs
     * during boot would resolve the stack before a change made in our boot
     * could reach it.
     *
     * Decided on the default channel's driver, not its name, so an application
     * whose stack is called something else is still handled. Idempotent, so an
     * application that already named the channel itself gets nothing added and
     * an Octane worker rebooting the container does not stack up copies.
     */
    public function addToTheApplicationsStack(): void
    {
        if (! $this->config->get('larabug.logs.enabled', true)) {
            return;
        }

        $default = $this->config->get('logging.default');

        if (! is_string($default) || $default === '' || $default === 'larabug-logs') {
            return;
        }

        $channel = $this->config->get("logging.channels.{$default}");

        // An application whose default names no channel at all is misconfigured
        // in a way that is not ours to repair.
        if (! is_array($channel)) {
            return;
        }

        if (($channel['driver'] ?? null) === 'stack') {
            $channels = $this->stackedChannels($channel);

            if (in_array('larabug-logs', $channels, true)) {
                return;
            }

            $this->config->set("logging.channels.{$default}.channels", [...$channels, 'larabug-logs']);

            return;
        }

        // A single channel, so there is no stack to join. Wrap it in one rather
        // than replacing it: the application's own logging has to carry on
        // writing exactly where it was writing before.
        $this->config->set('logging.channels.larabug-stack', [
            'driver' => 'stack',
            'channels' => [$default, 'larabug-logs'],
            'ignore_exceptions' => false,
        ]);

        $this->config->set('logging.default', 'larabug-stack');
    }

    /**
     * Point Laravel's deprecations channel at LaraBug.
     *
     * Laravel writes deprecations to a channel of their own, named by
     * `logging.deprecations.channel`, which is null unless the application
     * sets LOG_DEPRECATIONS_CHANNEL. So they are discarded before the default
     * stack, and with it `larabug-logs`, ever sees them.
     *
     * An application that sends them nowhere gets our channel. One that sends
     * them somewhere keeps that destination, with ours stacked next to it.
     * Called from `register()` for the same reason the default stack is
     * extended there, and idempotent for the same reasons too.
     * `logging.deprecations.trace` is left alone: Laravel reads it when it
     * writes the line, and the handler understands the line either way.
     */
    public function addToTheDeprecationsChannel(): void
    {
        if (! $this->config->get('larabug.logs.enabled', true)) {
            return;
        }

        if (! $this->config->get('larabug.logs.deprecations.enabled', true)) {
            return;
        }

        // Laravel only reads the setting when the application has not defined
        // a channel called `deprecations` itself, so that one is extended.
        $defined = $this->config->get('logging.channels.deprecations');

        if (is_array($defined)) {
            $this->addToTheDefinedDeprecationsChannel($defined);

            return;
        }

        // Older applications set it as a bare channel name, not an array.
        $setting = is_string($this->config->get('logging.deprecations'))
            ? 'logging.deprecations'
            : 'logging.deprecations.channel';

        $channel = $this->config->get($setting);

        if (in_array($channel, ['larabug-deprecations', 'larabug-deprecations-stack'], true)) {
            return;
        }

        $destinations = $this->deprecationDestinations($channel);

        if ($destinations === []) {
            $this->config->set($setting, 'larabug-deprecations');

            return;
        }

        $this->config->set('logging.channels.larabug-deprecations-stack', [
            'driver' => 'stack',
            'channels' => [...$destinations, 'larabug-deprecations'],
            'ignore_exceptions' => false,
        ]);

        $this->config->set($setting, 'larabug-deprecations-stack');
    }

    /**
     * @param  array<string, mixed>  $channel
     */
    private function addToTheDefinedDeprecationsChannel(array $channel): void
    {
        if (($channel['driver'] ?? null) === 'stack') {
            $channels = array_values(array_diff($this->stackedChannels($channel), ['larabug-logs', 'larabug-deprecations']));

            $this->config->set('logging.channels.deprecations.channels', [...$channels, 'larabug-deprecations']);

            return;
        }

        // A stack cannot name the channel it replaces, so the application's
        // channel moves under a name of our own and keeps writing as before.
        $this->config->set('logging.channels.larabug-deprecations-destination', $channel);

        $this->config->set('logging.channels.deprecations', array_filter([
            'driver' => 'stack',
            'name' => $channel['name'] ?? null,
            'channels' => ['larabug-deprecations-destination', 'larabug-deprecations'],
            'ignore_exceptions' => false,
        ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * The channels an application sends its deprecations to, none when it
     * sends them nowhere. Our own `larabug-logs` is never one of them: it would
     * ship every occurrence of a deprecation as a line of its own, which is
     * what our deprecations channel exists to prevent.
     *
     * @return array<int, string>
     */
    private function deprecationDestinations(mixed $channel): array
    {
        if (! is_string($channel) || in_array($channel, ['', 'null', 'larabug-logs'], true)) {
            return [];
        }

        $config = $this->config->get("logging.channels.{$channel}");

        if (! is_array($config)) {
            return [];
        }

        if (($config['driver'] ?? null) !== 'stack') {
            return [$channel];
        }

        $channels = $this->stackedChannels($config);

        if (! in_array('larabug-logs', $channels, true)) {
            return [$channel];
        }

        return array_values(array_diff($channels, ['larabug-logs']));
    }

    /**
     * @param  array<string, mixed>  $stack
     * @return array<int, string>
     */
    private function stackedChannels(array $stack): array
    {
        $channels = $stack['channels'] ?? [];

        // LOG_STACK=single,larabug-logs reaches the config as one string.
        if (is_string($channels)) {
            $channels = explode(',', $channels);
        }

        if (! is_array($channels)) {
            return [];
        }

        return array_values(array_filter($channels, 'is_string'));
    }
}
