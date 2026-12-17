<?php

declare(strict_types=1);

namespace LaraBug\Filters;

/**
 * The parts of a request that are credentials rather than diagnostics: the
 * headers that carry a key or a session, and the cookies that log a visitor in.
 *
 * Replaced with a marker rather than dropped, so a report still says the
 * request carried them. One list for request records and exception reports
 * alike, so the two never disagree about what is a secret.
 *
 * @internal
 */
final class SensitiveRequestData
{
    /**
     * What `requests.redact_headers` falls back to. The fallback matters: an
     * application that published its config before that key existed reads
     * nothing from the file, and an empty list would send its Authorization
     * header in full.
     *
     * @var array<int, string>
     */
    private static array $defaultHeaders = [
        'authorization',
        'cookie',
        'set-cookie',
        'x-api-key',
        'x-csrf-token',
        'x-xsrf-token',
        'proxy-authorization',
    ];

    /**
     * The header names to redact, lowercased.
     *
     * @return array<int, string>
     */
    public static function headerNames(): array
    {
        $names = config('larabug.requests.redact_headers', self::$defaultHeaders);

        if (! is_array($names)) {
            return self::$defaultHeaders;
        }

        return array_values(array_map(strtolower(...), array_filter($names, 'is_string')));
    }

    /**
     * Headers keyed by name, with the value of every sensitive one replaced.
     *
     * @param  array<array-key, mixed>  $headers
     * @return array<array-key, mixed>
     */
    public static function headers(array $headers, string $marker): array
    {
        $names = self::headerNames();

        foreach ($headers as $name => $value) {
            if (is_string($name) && in_array(strtolower($name), $names, true)) {
                $headers[$name] = $marker;
            }
        }

        return $headers;
    }

    /**
     * Cookies keyed by name, with the value of every one that logs a visitor
     * in replaced: the session cookie, and the "remember me" cookie of every
     * guard. Either one, sent back to the application, is that visitor's
     * session. Their names stay, since which cookies a request carried is
     * diagnostic.
     *
     * @param  array<array-key, mixed>  $cookies
     * @return array<array-key, mixed>
     */
    public static function cookies(array $cookies, string $marker): array
    {
        $session = config('session.cookie');

        foreach ($cookies as $name => $value) {
            if (! is_string($name)) {
                continue;
            }

            if ($name === $session || str_starts_with($name, 'remember_')) {
                $cookies[$name] = $marker;
            }
        }

        return $cookies;
    }
}
