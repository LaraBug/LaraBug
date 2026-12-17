<?php

declare(strict_types=1);

namespace LaraBug\Console;

use LaraBug\Requests\CacheEntry;
use LaraBug\Requests\QueryEntry;

/**
 * The queries, cache calls and outgoing HTTP calls one run made: one command,
 * or one scheduled task.
 *
 * The console counterpart to what a RequestMonitor holds for a request, in
 * the same entries, with offsets counted from the start of the run. One per
 * run, made when it starts and let go when it ends, so nothing of one run is
 * there for the next.
 *
 * A run is not a request in one respect: it can last hours. So what is kept
 * past the cap is chosen rather than whatever came first, and what was left
 * out is counted beside each list. See CappedEntries.
 */
class RunChildren
{
    protected readonly float $start;

    protected readonly CappedEntries $queries;

    protected readonly CappedEntries $cache;

    protected readonly CappedEntries $outgoing;

    /**
     * @param  float|null  $start  When the run began, as microtime(true). The
     *                             command or task passes the moment its own
     *                             duration is counted from, so no offset can
     *                             land past the end of the run.
     */
    public function __construct(protected readonly bool $recording = true, ?float $start = null)
    {
        $this->start = $start ?? microtime(true);

        // The request settings, not ones of its own: a cap on how many
        // statements one execution carries means the same thing whichever
        // kind it is, and the server reads one cap for both.
        $this->queries = new CappedEntries((int) config('larabug.requests.max_queries', 100));
        $this->cache = new CappedEntries((int) config('larabug.requests.max_cache_events', 100));
        $this->outgoing = new CappedEntries((int) config('larabug.requests.max_outgoing', 50));
    }

    /**
     * False for a run that is open only so that what happens inside it lands
     * nowhere: a worker, a command that is never reported, or any run while
     * this is switched off.
     */
    public function records(): bool
    {
        return $this->recording;
    }

    /**
     * Statements that are the same once normalised are one shape, and the
     * slowest are the ones kept past the cap.
     */
    public function recordQuery(string $sql, string $connection, float $durationMs): void
    {
        if ($this->queries->keepsNothing()) {
            $this->queries->drop();

            return;
        }

        $query = QueryEntry::from($sql, $connection, $durationMs);

        $query['start_ms'] = $this->startedAtMs($durationMs);

        $this->queries->add($query, $query['hash'], $durationMs);
    }

    /**
     * The first operations up to the cap, and a count of the rest.
     *
     * Not chosen the way queries are. A cache operation has no duration to
     * tell a slow one by, and telling a repeat needs the key templated, which
     * is the expensive part of a cache event: paid for every one of a hundred
     * thousand operations, it would cost the run more than the list is worth.
     * So the event is handed over as it is and only becomes an entry when
     * there is room for it, the call a request makes too.
     */
    public function recordCacheEvent(string $op, object $event): void
    {
        if ($this->cache->isFull()) {
            $this->cache->drop();

            return;
        }

        $operation = CacheEntry::from($op, $event);

        $operation['start_ms'] = $this->startedAtMs();

        $this->cache->add($operation, '', 0.0);
    }

    /**
     * Calls to the same method and templated url are one shape. A call that
     * never got a response has no duration, and outweighs every call that
     * did: it is the one worth opening the run for.
     *
     * @param  array<string, mixed>  $call
     */
    public function recordOutgoing(array $call): void
    {
        $durationMs = (float) ($call['duration_ms'] ?? 0);

        $call['start_ms'] = $this->startedAtMs($durationMs);

        $this->outgoing->add(
            $call,
            ($call['method'] ?? '').' '.($call['url'] ?? ''),
            empty($call['failed']) ? $durationMs : PHP_FLOAT_MAX,
        );
    }

    /**
     * Nothing at all for a run that did not record, so its report is the one
     * it has always been.
     *
     * @return array{
     *     queries?: array<int, array<string, mixed>>,
     *     queries_dropped?: int,
     *     cache?: array<int, array<string, mixed>>,
     *     cache_dropped?: int,
     *     outgoing_requests?: array<int, array<string, mixed>>,
     *     outgoing_requests_dropped?: int
     * }
     */
    public function toArray(): array
    {
        if (! $this->recording) {
            return [];
        }

        return [
            'queries' => $this->queries->all(),
            'queries_dropped' => $this->queries->dropped(),
            'cache' => $this->cache->all(),
            'cache_dropped' => $this->cache->dropped(),
            'outgoing_requests' => $this->outgoing->all(),
            'outgoing_requests_dropped' => $this->outgoing->dropped(),
        ];
    }

    /**
     * Where an event that has just finished began, as an offset from the
     * start of the run. Every event is reported once it is over, so that is
     * where we are now less however long it took. Floored at zero for the
     * same reason a request's offsets are: a clock that stepped backwards is
     * not worth a bar that starts before the run did.
     */
    protected function startedAtMs(float $durationMs = 0.0): float
    {
        $elapsedMs = (microtime(true) - $this->start) * 1000;

        return max(0.0, round($elapsedMs - $durationMs, 3));
    }
}
