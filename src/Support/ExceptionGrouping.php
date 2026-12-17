<?php

declare(strict_types=1);

namespace LaraBug\Support;

use Closure;
use Throwable;
use LaraBug\Concerns\Fingerprintable;

/**
 * What an exception report tells the server about how to group it into an
 * issue, beyond the class, file, line and message it already carries.
 *
 * Shared by every path that reports an exception, so a report from the
 * handler and the record of a failed job group the same way.
 */
class ExceptionGrouping
{
    /** @var (Closure(Throwable): ?string)|null */
    private static ?Closure $fingerprintCallback = null;

    private static int $maxFingerprintLength = 190;

    /** @param (callable(Throwable): ?string)|null $callback */
    public static function fingerprintUsing(?callable $callback): void
    {
        self::$fingerprintCallback = $callback === null
            ? null
            : Closure::fromCallable($callback);
    }

    /**
     * The fields to add to the report's exception, each left out when it
     * has nothing to say. A server that predates them ignores unknown keys,
     * so nothing has to be negotiated before they are sent.
     *
     * @return array{code?: string, fingerprint?: string}
     */
    public static function fields(Throwable $exception): array
    {
        return array_filter([
            'code' => self::code($exception),
            'fingerprint' => self::fingerprint($exception),
        ], fn (?string $value) => $value !== null);
    }

    /**
     * The exception's code as a string. For a database exception this is the
     * SQLSTATE, which keeps a deadlock and a missing table thrown from the
     * same line apart.
     */
    public static function code(Throwable $exception): ?string
    {
        $code = $exception->getCode();

        if (! is_int($code) && ! is_string($code)) {
            return null;
        }

        $code = (string) $code;

        if ($code === '' || $code === '0') {
            return null;
        }

        return $code;
    }

    /**
     * The exception's own answer wins over the callback's. Either one that
     * throws leaves the report without a fingerprint rather than without
     * the report.
     */
    public static function fingerprint(Throwable $exception): ?string
    {
        try {
            $fingerprint = $exception instanceof Fingerprintable
                ? $exception->larabugFingerprint()
                : null;

            if ($fingerprint === null && self::$fingerprintCallback !== null) {
                $fingerprint = (self::$fingerprintCallback)($exception);
            }
        } catch (Throwable) {
            return null;
        }

        return self::normalise($fingerprint);
    }

    protected static function normalise(mixed $fingerprint): ?string
    {
        if (! is_string($fingerprint)) {
            return null;
        }

        if (trim($fingerprint) === '') {
            return null;
        }

        // The report is encoded with JSON_THROW_ON_ERROR, so a raw hash or
        // other binary would cost the whole report, not just its fingerprint.
        if (! mb_check_encoding($fingerprint, 'UTF-8')) {
            return null;
        }

        return mb_substr($fingerprint, 0, self::$maxFingerprintLength);
    }
}
