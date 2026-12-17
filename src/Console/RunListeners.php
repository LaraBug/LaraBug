<?php

declare(strict_types=1);

namespace LaraBug\Console;

use Throwable;
use LaraBug\Requests\OutgoingEntry;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;

/**
 * The queries, cache calls and outgoing HTTP calls of a console process,
 * recorded against the run that made them.
 *
 * A request has had these since request monitoring existed, and real
 * applications do a good part of their work outside one: a nightly import, a
 * digest, a scheduled cleanup. Each of those is a run, a command or a
 * scheduled task, and whatever happens while one is open is handed to the
 * innermost one, so a command called by another command keeps its own.
 *
 * Commands and tasks open and close their runs here themselves, because their
 * own listeners build the records these have to end up in. A run can also be
 * opened without recording, which is how a queue worker, a scheduler and a
 * command that is never reported keep what happens inside them from landing
 * on whatever run encloses them. A job is not the worker that ran it.
 *
 * Outside every run nothing is kept at all, and there is no request to fall
 * back on: this is only subscribed in a console process. In a request the
 * request record already carries all three.
 *
 * One per process, held as a singleton, and every handler is wrapped: these
 * fire inside the application's own query or call, and a listener that throws
 * would surface there.
 */
class RunListeners
{
    /**
     * The runs in flight, innermost last, keyed by object id so one can close
     * out of order without disturbing the rest.
     *
     * @var array<int, RunChildren>
     */
    protected array $runs = [];

    /**
     * The innermost run, when it is one that records. Kept beside the stack
     * because it is read on every query of the process, and nearly always to
     * find there is nothing to do.
     */
    protected ?RunChildren $recording = null;

    public function __construct(protected readonly bool $enabled = true)
    {
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(QueryExecuted::class, $this->onQueryExecuted(...));
        $events->listen(CacheHit::class, $this->onCacheHit(...));
        $events->listen(CacheMissed::class, $this->onCacheMissed(...));
        $events->listen(KeyWritten::class, $this->onCacheWritten(...));
        $events->listen(KeyForgotten::class, $this->onCacheForgotten(...));

        // Outgoing HTTP via the client's own events, the same as a request.
        $events->listen(ResponseReceived::class, $this->onOutgoingRequest(...));
        $events->listen(ConnectionFailed::class, $this->onOutgoingRequest(...));
    }

    /**
     * Start a run whose queries, cache calls and outgoing calls are recorded
     * on its own record.
     */
    public function open(?float $start = null): RunChildren
    {
        return $this->push(new RunChildren($this->enabled, $start));
    }

    /**
     * Start a run that keeps nothing, and keeps what happens inside it from
     * whatever run encloses it.
     */
    public function openWithoutRecording(): RunChildren
    {
        return $this->push(new RunChildren(false));
    }

    /**
     * End a run: what happens from here on goes to whatever encloses it.
     */
    public function close(RunChildren $run): void
    {
        unset($this->runs[spl_object_id($run)]);

        $this->recording = $this->innermostThatRecords();
    }

    public function onQueryExecuted(object $event): void
    {
        $run = $this->recording;

        if ($run === null) {
            return;
        }

        $this->guard(function () use ($run, $event) {
            // Inside DB::pretend() nothing ran: `migrate --pretend` would
            // otherwise read as a run of statements that took no time at all.
            if (($event->connection ?? null)?->pretending()) {
                return;
            }

            $run->recordQuery(
                (string) $event->sql,
                (string) $event->connectionName,
                (float) $event->time,
            );
        });
    }

    public function onCacheHit(object $event): void
    {
        $this->recordCacheEvent('hit', $event);
    }

    public function onCacheMissed(object $event): void
    {
        $this->recordCacheEvent('miss', $event);
    }

    public function onCacheWritten(object $event): void
    {
        $this->recordCacheEvent('write', $event);
    }

    public function onCacheForgotten(object $event): void
    {
        $this->recordCacheEvent('forget', $event);
    }

    public function onOutgoingRequest(object $event): void
    {
        $run = $this->recording;

        if ($run === null) {
            return;
        }

        $this->guard(function () use ($run, $event) {
            $call = OutgoingEntry::from($event);

            if ($call === null) {
                return;
            }

            $run->recordOutgoing($call);
        });
    }

    protected function recordCacheEvent(string $op, object $event): void
    {
        $run = $this->recording;

        if ($run === null) {
            return;
        }

        $this->guard(fn () => $run->recordCacheEvent($op, $event));
    }

    protected function push(RunChildren $run): RunChildren
    {
        $this->runs[spl_object_id($run)] = $run;

        $this->recording = $this->innermostThatRecords();

        return $run;
    }

    protected function innermostThatRecords(): ?RunChildren
    {
        $innermost = end($this->runs);

        if ($innermost === false) {
            return null;
        }

        return $innermost->records() ? $innermost : null;
    }

    protected function guard(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable) {
            // Never let instrumentation surface in the application's own stack.
        }
    }
}
