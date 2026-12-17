<?php

declare(strict_types=1);

namespace LaraBug\Requests;

use Throwable;

/**
 * The shape of one outgoing HTTP call, whichever execution it lands on.
 *
 * Read off the Http client's own events, a response received or a connection
 * that failed, so no handler stack has to be pushed onto a Guzzle client we do
 * not own.
 */
class OutgoingEntry
{
    /**
     * Null when the event carries no request to describe.
     *
     * @return array{
     *     method: string,
     *     host: string,
     *     url: string,
     *     status_code: int,
     *     duration_ms: float,
     *     failed: int,
     *     error: string
     * }|null
     */
    public static function from(object $event): ?array
    {
        $request = $event->request ?? null;

        if ($request === null) {
            return null;
        }

        // ConnectionFailed carries no response: the call never completed.
        $response = $event->response ?? null;
        $failed = $response === null;

        $url = (string) $request->url();

        return [
            'method' => (string) $request->method(),
            'host' => (string) parse_url($url, PHP_URL_HOST),
            'url' => static::strippedUrl($url),
            'status_code' => $response ? (int) $response->status() : 0,
            'duration_ms' => static::duration($response),
            'failed' => $failed ? 1 : 0,
            'error' => static::error($event, $failed),
        ];
    }

    /**
     * The url with its query values stripped, the names kept, the same stance
     * the request path takes. Rebuilt rather than regexed so a value carrying
     * an & or = of its own cannot smuggle itself back in.
     *
     * The path is templated the way a cache key is: `/v1/customers/cus_4821`
     * and `/v1/customers/cus_93` are one call site, not two. The house rule is
     * already this everywhere else, routes become `/api/users/{id}` and
     * queries become fingerprints, and an id in a path is the same instance
     * shaped value in a different position.
     */
    protected static function strippedUrl(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false) {
            return '';
        }

        $rebuilt = (isset($parts['scheme']) ? $parts['scheme'].'://' : '')
            .($parts['host'] ?? '')
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .CacheKeyTemplate::template($parts['path'] ?? '');

        if (! isset($parts['query']) || $parts['query'] === '') {
            return $rebuilt;
        }

        parse_str($parts['query'], $params);

        $names = implode('&', array_map(fn ($key) => $key.'=', array_keys($params)));

        return $names === '' ? $rebuilt : $rebuilt.'?'.$names;
    }

    /**
     * The round trip in milliseconds, off Guzzle's transfer stats which the
     * Http client hangs on the response. Zero when the call never got one.
     */
    protected static function duration(?object $response): float
    {
        if ($response === null) {
            return 0.0;
        }

        $stats = $response->transferStats ?? null;

        if ($stats === null || ! method_exists($stats, 'getTransferTime') || $stats->getTransferTime() === null) {
            return 0.0;
        }

        return round($stats->getTransferTime() * 1000, 3);
    }

    /**
     * A short reason a call failed, for the ones that never got a response.
     * ConnectionFailed grew an exception in later Laravel; older versions carry
     * only the request, so a generic marker is the most that can be said.
     */
    protected static function error(object $event, bool $failed): string
    {
        if (! $failed) {
            return '';
        }

        if (isset($event->exception) && $event->exception instanceof Throwable) {
            return mb_substr($event->exception->getMessage(), 0, 255);
        }

        return 'Connection failed';
    }
}
