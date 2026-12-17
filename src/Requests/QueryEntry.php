<?php

declare(strict_types=1);

namespace LaraBug\Requests;

/**
 * The shape of one query entry, whichever execution it lands on.
 *
 * A request, a command and a scheduled task all carry the same entry, so a
 * statement reads the same wherever it ran and groups under the same hash.
 */
class QueryEntry
{
    /**
     * The statement is kept with its placeholders and the bindings never get
     * this far: a value in a WHERE clause is customer data, and the safest
     * place to not send it is the place it would otherwise be collected.
     *
     * @return array{
     *     sql: string,
     *     hash: string,
     *     connection: string,
     *     duration_ms: float
     * }
     */
    public static function from(string $sql, string $connection, float $durationMs): array
    {
        $normalised = QueryNormaliser::normalise($sql);

        return [
            'sql' => $normalised,
            'hash' => QueryNormaliser::hash($connection, $normalised),
            'connection' => $connection,
            'duration_ms' => round($durationMs, 3),
        ];
    }
}
