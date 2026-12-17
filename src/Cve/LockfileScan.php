<?php

namespace LaraBug\Cve;

use Throwable;
use LaraBug\Http\Client;
use LaraBug\Support\LimitBackoff;
use LaraBug\Scanners\NpmLockScanner;
use Psr\Http\Message\ResponseInterface;
use LaraBug\Scanners\ComposerLockScanner;

/**
 * The request trigger for CVE scans, which keeps nothing in the application.
 *
 * The lockfiles go to the server at two moments. After every composer install
 * or update, which runs package:discover, so every deploy that changes a
 * dependency is scanned. And when the server asks: it puts
 * X-LaraBug-Lockfile-Wanted on an answer, naming the lockfiles (composer,
 * npm) it has had none of from the project for a day. Those are sent once per
 * process, after the response where there is one, never while the request is
 * still being served.
 *
 * Whether one was already sent is remembered in memory only: under PHP-FPM
 * that is the request, in a worker or under Octane the worker. The server
 * decides how often it asks.
 */
class LockfileScan
{
    /** @var array<string, true> Lockfiles the server asked for that are still to go. */
    protected static array $wanted = [];

    /** @var array<string, true> Lockfiles this process has sent, or tried to. */
    protected static array $sent = [];

    protected static bool $deferred = false;

    protected static ?Client $sendAfterThisSend = null;

    protected static bool $sending = false;

    /** @var array<int, string> */
    protected static array $kinds = ['composer', 'npm'];

    /**
     * Read what an answer from the server asks for. Called for every answer,
     * so it does as little as it can.
     */
    public static function noteAnswer(ResponseInterface $response, Client $client): void
    {
        try {
            $header = $response->getHeaderLine('X-LaraBug-Lockfile-Wanted');

            if ($header === '' || static::$sending || ! static::triggersOnRequest()) {
                return;
            }

            foreach (explode(',', strtolower($header)) as $kind) {
                $kind = trim($kind);

                if (in_array($kind, static::$kinds, true) && ! isset(static::$sent[$kind])) {
                    static::$wanted[$kind] = true;
                }
            }

            if (static::$wanted === []) {
                return;
            }

            static::defer($client);
        } catch (Throwable) {
            //
        }
    }

    /**
     * After package:discover: every lockfile scanning is on for.
     */
    public static function afterInstall(Client $client): void
    {
        if (! static::triggersOnRequest()) {
            return;
        }

        static::send($client, static::$kinds);
    }

    /**
     * Send what the server asked for, if anything is still to go.
     */
    public static function sendWanted(Client $client): void
    {
        $kinds = array_keys(static::$wanted);

        static::$wanted = [];

        if ($kinds === []) {
            return;
        }

        static::send($client, $kinds);
    }

    /**
     * @internal For tests, which share one process and its static state.
     */
    public static function reset(): void
    {
        static::$wanted = [];
        static::$sent = [];
        static::$deferred = false;
        static::$sending = false;
        static::$sendAfterThisSend = null;
    }

    /**
     * Called by the client once a send has returned. A console process has
     * nobody waiting on it, so what the server asked for goes right away.
     */
    public static function afterSend(): void
    {
        $client = static::$sendAfterThisSend;

        if ($client === null) {
            return;
        }

        static::$sendAfterThisSend = null;
        static::$deferred = false;

        static::sendWanted($client);
    }

    /**
     * A web request leaves it to the end of the request: Laravel's
     * terminating callbacks run after the response has gone out, and one added
     * while they run still runs. Telemetry sent from a shutdown function
     * arrives after them, so a shutdown function is the fallback. Whichever
     * comes first sends, the other finds nothing left.
     */
    protected static function defer(Client $client): void
    {
        if (static::$deferred) {
            return;
        }

        static::$deferred = true;

        if (app()->runningInConsole()) {
            static::$sendAfterThisSend = $client;

            return;
        }

        $send = function () use ($client) {
            static::$deferred = false;

            static::sendWanted($client);
        };

        app()->terminating($send);
        register_shutdown_function($send);
    }

    /**
     * @param  array<int, string>  $kinds
     */
    protected static function send(Client $client, array $kinds): void
    {
        if (static::$sending) {
            return;
        }

        static::$sending = true;

        try {
            foreach ($kinds as $kind) {
                static::$sent[$kind] = true;
            }

            if (! $client->hasCredentials()) {
                return;
            }

            // A CVE finding is an issue, and the issue limit is reached for now.
            if (! LimitBackoff::allows(LimitBackoff::ISSUES)) {
                return;
            }

            $payload = static::payload($kinds);

            if ($payload === []) {
                return;
            }

            $response = $client->reportLockfiles(['type' => 'cve_scan', ...$payload]);

            LimitBackoff::record($response, LimitBackoff::ISSUES);
        } catch (Throwable) {
            // Never let a CVE scan reach the application, or fail an install.
        } finally {
            static::$sending = false;
        }
    }

    /**
     * @param  array<int, string>  $kinds
     * @return array<string, array<string, mixed>>
     */
    protected static function payload(array $kinds): array
    {
        $environment = config('larabug.cve.environment') ?: config('app.env');

        return array_filter([
            'composer_lock' => in_array('composer', $kinds, true)
                ? app(ComposerLockScanner::class)->scan(
                    config('larabug.cve.lock_path'),
                    (bool) config('larabug.cve.include_dev', false),
                    $environment,
                )
                : null,
            'npm_lock' => in_array('npm', $kinds, true) && config('larabug.cve.npm', true)
                ? app(NpmLockScanner::class)->scan($environment)
                : null,
        ]);
    }

    protected static function triggersOnRequest(): bool
    {
        if (! filter_var(config('larabug.cve.enabled', true), FILTER_VALIDATE_BOOL)) {
            return false;
        }

        return in_array(strtolower((string) config('larabug.cve.trigger', 'both')), ['request', 'both'], true);
    }
}
