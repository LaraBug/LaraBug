<?php

namespace LaraBug\Support;

/**
 * Runs work on the side once the response is out, where there is one.
 */
class AfterResponse
{
    /**
     * On a web request, and under Octane, the application's terminating
     * callbacks run once the response is sent. A queue worker or command has
     * no response to wait for.
     */
    public static function isPossible(): bool
    {
        if (! app()->runningInConsole()) {
            return true;
        }

        // Octane serves requests from a console process, and runs the
        // terminating callbacks once each response is sent.
        return ! empty($_SERVER['LARAVEL_OCTANE']) || ! empty($_ENV['LARAVEL_OCTANE']) || getenv('LARAVEL_OCTANE');
    }

    /**
     * After the response when there is one, right away otherwise.
     */
    public static function run(callable $callback): void
    {
        if (static::isPossible()) {
            app()->terminating($callback);

            return;
        }

        $callback();
    }
}
