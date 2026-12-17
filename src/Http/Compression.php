<?php

namespace LaraBug\Http;

use Throwable;
use Psr\Http\Message\ResponseInterface;

/**
 * Whether a body goes to the server gzip compressed, and what the server's
 * answers say about whether it may.
 *
 * A server from before compression cannot read a gzip body, and it does not
 * say so with a 415: it finds no project in the body and answers 404, or
 * finds no exception and answers 422. So nothing is compressed until the
 * server has said that it reads gzip, with Accept-Encoding: gzip on one of
 * its answers (RFC 7694), and a refusal without that header takes it back.
 *
 * What a server said is kept in a small file beside the other state the
 * package keeps, since under PHP-FPM a process forgets everything when its
 * request ends, and is read once per process. The bodies themselves are
 * compressed in memory and never written anywhere.
 */
class Compression
{
    /** @var array<string, bool> Server URL => whether it reads gzip, once this process knows. */
    protected static array $readsGzip = [];

    protected static ?string $statePath = null;

    public function __construct(protected readonly string $server)
    {
    }

    public static function forConfiguredServer(): self
    {
        return new self((string) config('larabug.server'));
    }

    /**
     * The body gzip compressed, or null when it is sent as it is.
     */
    public function compress(string $body): ?string
    {
        if (! config('larabug.compression.enabled', true)) {
            return null;
        }

        if (strlen($body) < (int) config('larabug.compression.threshold', 1024)) {
            return null;
        }

        if (! function_exists('gzencode')) {
            return null;
        }

        if (! $this->serverReadsGzip()) {
            return null;
        }

        // The fastest level. It takes 0.6 ms on a batch of a hundred requests
        // where the default takes 1.4, for a body a quarter larger, and it
        // runs while the application's worker is still held.
        $compressed = @gzencode($body, 1);

        return is_string($compressed) ? $compressed : null;
    }

    /**
     * Whether the server could not read a compressed body, which then has to
     * go again as it is.
     *
     * A server that reads gzip refuses one with a 400 when it is not valid
     * gzip and a 413 when it inflates past what it accepts. Any other refusal
     * without the header is a server, or something in front of it, that read
     * the gzip as JSON. A 429 is about the rate, not the body.
     */
    public function refusedCompressedBody(ResponseInterface $response): bool
    {
        $status = $response->getStatusCode();

        if (in_array($status, [400, 413, 415], true)) {
            return true;
        }

        if ($status < 400 || $status >= 500 || $status === 429) {
            return false;
        }

        return ! $this->advertisesGzip($response);
    }

    /**
     * Remember what an answer says about the server.
     *
     * A 5xx without the header says nothing: a proxy or a load balancer in
     * front of the server answers those too.
     */
    public function learnFrom(ResponseInterface $response): void
    {
        if ($this->advertisesGzip($response)) {
            $this->remember(true);

            return;
        }

        if ($response->getStatusCode() < 500) {
            $this->remember(false);
        }
    }

    /**
     * @internal For tests, which share one process and its static state.
     */
    public static function reset(?string $statePath = null): void
    {
        static::$readsGzip = [];
        static::$statePath = $statePath;
    }

    /**
     * The file goes once it no longer says anything: compression is switched
     * off, or it names a server this application no longer sends to. Removed
     * otherwise only with --all, after which the next answer from the server
     * says again whether it reads gzip.
     *
     * @return array<string, string> Path => why it goes.
     */
    public function prune(bool $everything = false, bool $dryRun = false): array
    {
        try {
            $removed = [];
            $path = $this->statePath();

            if (is_file($path)) {
                $reason = match (true) {
                    $everything => 'state, removed with --all',
                    ! config('larabug.compression.enabled', true) => 'state of compression, which is switched off',
                    @file_get_contents($path) !== $this->server => 'state about a server this application no longer sends to',
                    default => null,
                };

                if ($reason !== null) {
                    LocalFiles::remove($path, $reason, $dryRun, $removed);
                }

                if (! $dryRun) {
                    unset(static::$readsGzip[$this->server]);
                }
            }

            $temporaryFile = '/^'.preg_quote(basename($path), '/').'\.[0-9a-f]{8}\.tmp$/';

            foreach (LocalFiles::temporaryFiles(dirname($path), $temporaryFile, $everything) as $temporary) {
                LocalFiles::remove($temporary, 'temporary file of a write that never finished', $dryRun, $removed);
            }

            return $removed;
        } catch (Throwable) {
            return [];
        }
    }

    protected function serverReadsGzip(): bool
    {
        return static::$readsGzip[$this->server] ??= $this->stateSaysServerReadsGzip();
    }

    protected function stateSaysServerReadsGzip(): bool
    {
        try {
            $path = $this->statePath();

            return is_file($path) && @file_get_contents($path) === $this->server;
        } catch (Throwable) {
            return false;
        }
    }

    protected function remember(bool $readsGzip): void
    {
        if ($this->serverReadsGzip() === $readsGzip) {
            return;
        }

        static::$readsGzip[$this->server] = $readsGzip;

        try {
            $path = $this->statePath();

            if (! $readsGzip) {
                @unlink($path);

                return;
            }

            LocalFiles::write($path, $this->server);
        } catch (Throwable) {
            //
        }
    }

    protected function advertisesGzip(ResponseInterface $response): bool
    {
        foreach ($response->getHeader('Accept-Encoding') as $value) {
            foreach (explode(',', $value) as $coding) {
                if (strtolower(trim(explode(';', $coding)[0])) === 'gzip') {
                    return true;
                }
            }
        }

        return false;
    }

    protected function statePath(): string
    {
        return static::$statePath ?? storage_path('larabug/accepts-gzip');
    }
}
