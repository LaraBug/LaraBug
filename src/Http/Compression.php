<?php

namespace LaraBug\Http;

use Psr\Http\Message\ResponseInterface;

/**
 * Whether a body goes to the server gzip compressed, and what the server's
 * answers say about whether it may.
 *
 * Compressed unless this process has learned otherwise. A server from before
 * compression cannot read a gzip body, and it does not say so with a 415: it
 * finds no project in the body and answers 404, or finds no exception and
 * answers 422. Such a refusal without Accept-Encoding: gzip on it (RFC 7694)
 * has the body sent again as it is, and nothing is compressed for that
 * server for the rest of the process. An answer with the header takes that
 * back.
 *
 * What a server said is kept in memory only. The package keeps nothing in
 * the application, so under PHP-FPM a self hosted server from before
 * compression is sent the first compressed body of every request twice.
 * LB_COMPRESS=false avoids that. Bodies are compressed in memory and never
 * written anywhere.
 */
class Compression
{
    /** @var array<string, bool> Server URL => whether it reads gzip, once this process knows. */
    protected static array $readsGzip = [];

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
     * Remember what an answer to a compressed body says about the server.
     * Only a refusal says it cannot read gzip, and only the header says it
     * can: a 2xx to an uncompressed body says nothing either way.
     */
    public function learnFrom(ResponseInterface $response, bool $wasCompressed): void
    {
        if ($this->advertisesGzip($response)) {
            static::$readsGzip[$this->server] = true;

            return;
        }

        if ($wasCompressed && $this->refusedCompressedBody($response)) {
            static::$readsGzip[$this->server] = false;
        }
    }

    /**
     * @internal For tests, which share one process and its static state.
     */
    public static function reset(): void
    {
        static::$readsGzip = [];
    }

    protected function serverReadsGzip(): bool
    {
        return static::$readsGzip[$this->server] ?? true;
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
}
