<?php

declare(strict_types=1);

namespace LaraBug\Console;

use Throwable;
use LaraBug\Requests\TraceContext;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;

/**
 * The events that fill in a scheduled task record.
 *
 * Subscribed only when scheduled task tracking is on. The in-flight counter it
 * keeps is what the command listener reads to bow out while a task is running,
 * so a scheduled command run is counted once, against the schedule.
 */
class ScheduledTaskListeners
{
    /**
     * How many scheduled tasks are running right now. The command listener
     * reads this to attribute a scheduled command run to the schedule rather
     * than to commands. A counter, not a flag, because a task can, in
     * principle, run inside another.
     */
    public static int $inFlight = 0;

    /** @var array<int, float> Start marks, keyed by task object id. */
    protected array $startedAt = [];

    /**
     * What the tasks in flight are doing, keyed by task object id.
     *
     * Only what happens in the scheduler's own process: a closure, an
     * invokable, a job dispatched on the sync connection, a command called
     * from one of those. A task the scheduler starts as a process of its own,
     * which is every `command()` and `exec()`, does its work over there, where
     * it is a command and reports as one.
     *
     * @var array<int, RunChildren>
     */
    protected array $runs = [];

    public function __construct(
        protected readonly ScheduledTaskBuffer $buffer,
        protected readonly RunListeners $runListeners = new RunListeners(),
    ) {
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(ScheduledTaskStarting::class, $this->onScheduledTaskStarting(...));
        $events->listen(ScheduledTaskFinished::class, $this->onScheduledTaskFinished(...));
        $events->listen(ScheduledTaskFailed::class, $this->onScheduledTaskFailed(...));
        $events->listen(ScheduledTaskSkipped::class, $this->onScheduledTaskSkipped(...));
    }

    public function onScheduledTaskStarting(object $event): void
    {
        $this->guard(function () use ($event) {
            self::$inFlight++;

            // Each task is its own unit of work, so it gets its own trace, the
            // same as a queued job or a command.
            TraceContext::reset();
            TraceContext::id();

            $task = $event->task ?? null;

            if (! is_object($task)) {
                return;
            }

            $this->startedAt[spl_object_id($task)] = $start = microtime(true);

            // A start with no finish before it would leave its run open for
            // the rest of the process.
            $this->closeRun($task);

            // The package's own task is never reported, so what it does is
            // not kept, nor left for whatever run encloses the scheduler.
            $this->runs[spl_object_id($task)] = $this->isOwnTask($task)
                ? $this->runListeners->openWithoutRecording()
                : $this->runListeners->open($start);
        });
    }

    public function onScheduledTaskFinished(object $event): void
    {
        $this->record($event, 'ran');
    }

    public function onScheduledTaskFailed(object $event): void
    {
        $this->record($event, 'failed');
    }

    public function onScheduledTaskSkipped(object $event): void
    {
        // A skipped task never started, so the in-flight counter was not raised
        // for it and nothing needs releasing here.
        $this->guard(function () use ($event) {
            if ($this->isOwnTask($event->task ?? null)) {
                return;
            }

            $this->buffer->add($this->toRecord($event->task ?? null, 'skipped', 0.0));
        });
    }

    protected function record(object $event, string $status): void
    {
        $this->guard(function () use ($event, $status) {
            if (self::$inFlight > 0) {
                self::$inFlight--;
            }

            $task = $event->task ?? null;
            $duration = $this->duration($task, $event);

            // Closed whether or not the task is reported, and before the
            // record is built: a run left open would take what the next task
            // does.
            $children = $this->closeRun($task);

            if ($this->isOwnTask($task)) {
                return;
            }

            $this->buffer->add([
                ...$this->toRecord($task, $status, $duration),

                // The queries, cache calls and outgoing calls it made in this
                // process, with how many of each were left out. A task that
                // failed carries what it got to. Not there for a task whose
                // start was never seen here, a background task finishing in
                // `schedule:finish` among them.
                ...$children,
            ]);
        });
    }

    /**
     * End the run a task opened, and hand over what it recorded. Empty when
     * the task has none open.
     *
     * @return array<string, mixed>
     */
    protected function closeRun(mixed $task): array
    {
        if (! is_object($task)) {
            return [];
        }

        $run = $this->runs[spl_object_id($task)] ?? null;

        if ($run === null) {
            return [];
        }

        unset($this->runs[spl_object_id($task)]);

        $this->runListeners->close($run);

        return $run->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    protected function toRecord(mixed $task, string $status, float $duration): array
    {
        return [
            'task' => $this->taskName($task),
            'expression' => is_object($task) ? (string) ($task->expression ?? '') : '',
            'status' => $status,
            'duration_ms' => round($duration, 3),
            'trace_id' => TraceContext::id(),
            'parent_trace_id' => TraceContext::parentId() ?? '',
            'without_overlapping' => (is_object($task) && ! empty($task->withoutOverlapping)) ? 1 : 0,
            'environment' => (string) config('app.env'),
            'release' => (string) config('larabug.project_version', ''),
            'host' => (string) gethostname(),
            'ran_at' => gmdate('Y-m-d H:i:s'),
        ];
    }

    /**
     * How long the task ran, from the mark its starting left. The finished
     * event also carries a runtime, but a start mark works for failed too,
     * which does not.
     */
    protected function duration(mixed $task, object $event): float
    {
        if (is_object($task)) {
            $key = spl_object_id($task);

            if (isset($this->startedAt[$key])) {
                $duration = (microtime(true) - $this->startedAt[$key]) * 1000;

                unset($this->startedAt[$key]);

                return $duration;
            }
        }

        // A finished event carries the runtime in seconds; fall back to it.
        if (isset($event->runtime)) {
            return (float) $event->runtime * 1000;
        }

        return 0.0;
    }

    /**
     * Whether this is a task the package schedules for itself rather than one
     * the application wrote. `larabug:flush` runs every minute behind a check
     * that is false whenever the retry buffer is empty, which is nearly
     * always, so reporting it sent a skip a minute: about 1,440 a day, counted
     * against the application's quota and listed as part of its schedule.
     *
     * It still counts as in flight while it runs, so the command listener
     * keeps leaving it to the schedule and it is not reported as a command
     * either.
     */
    protected function isOwnTask(mixed $task): bool
    {
        $name = $this->taskName($task);

        return $name === 'larabug:flush' || str_starts_with($name, 'larabug:flush ');
    }

    /**
     * A readable name for a task: a scheduled command has its command string,
     * a closure its description or nothing worth a name.
     */
    protected function taskName(mixed $task): string
    {
        if (! is_object($task)) {
            return '';
        }

        if (method_exists($task, 'getSummaryForDisplay')) {
            $summary = (string) $task->getSummaryForDisplay();

            if ($summary !== '') {
                return $this->cleanCommand($summary);
            }
        }

        if (! empty($task->description)) {
            return (string) $task->description;
        }

        if (! empty($task->command)) {
            return $this->cleanCommand((string) $task->command);
        }

        return 'Closure';
    }

    /**
     * Strip the php binary and artisan prelude a scheduled command's string
     * carries, leaving the command as it would be typed.
     */
    protected function cleanCommand(string $command): string
    {
        if (preg_match("/artisan'?\s+(.*)$/", $command, $matches)) {
            return trim($matches[1]);
        }

        return $command;
    }

    protected function guard(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable) {
            // Never let instrumentation surface in the application's own output.
        }
    }
}
