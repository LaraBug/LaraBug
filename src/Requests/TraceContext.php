<?php

declare(strict_types=1);

namespace LaraBug\Requests;

/**
 * One id shared by everything this execution reports, and the id of the
 * execution that caused it.
 *
 * The request record, the log lines written during it and the exception it
 * threw all carry the same trace id, which is what lets the panel show the
 * lines leading up to an error rather than three unrelated lists.
 *
 * A job dispatched by that request, or a second monitored application it
 * called, is a separate execution and keeps a trace of its own. What joins the
 * two is the parent id: two stories stay two stories, and the step between
 * them can still be walked.
 *
 * Static because the things that need it cannot reach each other: a Monolog
 * handler, an exception reporter and a middleware share no object, and passing
 * an id between them would mean touching every one of their signatures.
 */
class TraceContext
{
    protected static ?string $traceId = null;

    protected static ?string $parentTraceId = null;

    public static function id(): string
    {
        return self::$traceId ??= self::generate();
    }

    /**
     * Whether something in this execution has started a trace yet, without
     * starting one the way id() would.
     */
    public static function started(): bool
    {
        return self::$traceId !== null;
    }

    /**
     * The execution that caused this one, or null when this one began on its
     * own: an untraced console command, or a request nobody we monitor made.
     */
    public static function parentId(): ?string
    {
        return self::$parentTraceId;
    }

    /**
     * The layout is the same bargain Str::orderedUuid() strikes: 48 bits of
     * millisecond timestamp in front, random after, so ids sort by creation
     * and a range scan stays possible later.
     */
    protected static function generate(): string
    {
        $milliseconds = (int) round(microtime(true) * 1000);
        $hex = str_pad(dechex($milliseconds), 12, '0', STR_PAD_LEFT);

        $random = bin2hex(random_bytes(10));

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($random, 0, 4),
            substr($random, 4, 4),
            substr($random, 8, 12)
        );
    }

    /**
     * Starts a new trace. Called when a queued job or a console command begins,
     * because those are separate executions from the request that dispatched
     * them and sharing an id would merge two stories into one.
     */
    public static function reset(): void
    {
        self::$traceId = null;
        self::$parentTraceId = null;
    }

    /**
     * Starts a new trace that names the execution it came out of.
     *
     * Same fresh id reset() gives, plus the parent, so nothing downstream has
     * to know whether this execution was caused by another one. An empty or
     * missing parent is not an error: most executions have none.
     */
    public static function startChild(?string $parentTraceId): void
    {
        self::reset();

        self::$parentTraceId = ($parentTraceId === null || $parentTraceId === '') ? null : $parentTraceId;
    }
}
