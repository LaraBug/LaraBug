<?php

namespace LaraBug\Cve;

use Throwable;
use LaraBug\Http\Client;
use Psr\Http\Message\ResponseInterface;
use LaraBug\Scanners\ComposerLockScanner;

/**
 * Sends composer.lock for a CVE scan without the application's scheduler and
 * without storing anything: after every composer install or update (when
 * Composer runs package:discover), and once per process when LaraBug's
 * response to a report says it has had no lockfile from the project for a day.
 *
 * Both only with the CVE trigger set to request or both, and with keys. Both
 * use a short timeout and never throw.
 */
class LockfileSender
{
    /** Seconds a lockfile send may take before it is given up. */
    protected static float $timeout = 5.0;

    protected static string $wantedHeader = 'X-LaraBug-Lockfile-Wanted';

    /** Whether this process has already taken up the server's ask. */
    protected static bool $answered = false;

    protected ComposerLockScanner $scanner;

    public function __construct(ComposerLockScanner $scanner)
    {
        $this->scanner = $scanner;
    }

    /**
     * After package:discover. The install itself is not a request, so there is
     * nothing to wait for.
     */
    public function sendAfterInstall(Client $client): void
    {
        if (! $this->enabled() || ! $client->hasKeys()) {
            return;
        }

        $this->send($client);
    }

    /**
     * After a report. On a web request (or under Octane) the lockfile goes
     * once the response is out, so it never holds the request up. A queue
     * worker or command has no response to wait for and sends it right away.
     */
    public function sendIfWanted(ResponseInterface $response, Client $client): void
    {
        if (static::$answered || ! $this->asksForComposerLock($response)) {
            return;
        }

        if (! $this->enabled() || ! $client->hasKeys()) {
            return;
        }

        static::$answered = true;

        $send = function () use ($client) {
            $this->send($client);
        };

        if ($this->canWaitForResponse()) {
            app()->terminating($send);

            return;
        }

        $send();
    }

    /**
     * Whether the scan went in. Never throws.
     */
    public function send(Client $client): bool
    {
        try {
            $payload = $this->scanner->scan(
                config('larabug.cve.lock_path'),
                (bool) config('larabug.cve.include_dev', false),
                config('larabug.cve.environment') ?: config('app.env')
            );

            if ($payload === null) {
                return false;
            }

            $response = $client->reportWithin([
                'type' => 'cve_scan',
                'composer_lock' => $payload,
            ], static::$timeout);

            $status = $response ? $response->getStatusCode() : 0;

            return $status >= 200 && $status < 300;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * The request and both triggers send on their own; schedule leaves it to
     * the scheduler.
     */
    public function enabled(): bool
    {
        if (! config('larabug.cve.enabled', true)) {
            return false;
        }

        $trigger = strtolower((string) config('larabug.cve.trigger', 'both'));

        return in_array($trigger, ['request', 'both'], true);
    }

    protected function asksForComposerLock(ResponseInterface $response): bool
    {
        $kinds = array_map(function ($kind) {
            return strtolower(trim($kind));
        }, explode(',', $response->getHeaderLine(static::$wantedHeader)));

        return in_array('composer', $kinds, true);
    }

    protected function canWaitForResponse(): bool
    {
        if (! app()->runningInConsole()) {
            return true;
        }

        // Octane serves requests from a console process, and runs the
        // terminating callbacks once each response is sent.
        return ! empty($_SERVER['LARAVEL_OCTANE']) || ! empty($_ENV['LARAVEL_OCTANE']) || getenv('LARAVEL_OCTANE');
    }
}
