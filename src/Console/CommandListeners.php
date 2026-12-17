<?php

declare(strict_types=1);

namespace LaraBug\Console;

use Throwable;
use LaraBug\Mail\MailListeners;
use LaraBug\Requests\TraceContext;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;

/**
 * The events that fill in a command record.
 *
 * Subscribed only when command tracking is on. The handlers are stacked rather
 * than keyed on a single current command, because a command can call another
 * (Artisan::call) and a finish has to match the start it belongs to.
 */
class CommandListeners
{
    /** @var array<int, array<string, mixed>> The commands in flight. */
    protected array $stack = [];

    /**
     * Commands whose queries, cache calls and outgoing calls are never
     * recorded, whether or not the command itself is reported.
     *
     * A worker, a scheduler and a server run until they are stopped, so there
     * is no end of the run to send anything at, and what happens inside one is
     * a job, a task or a request with a record of its own. Most of these are
     * in commands.ignore as well. They are named here too because a published
     * config replaces that list as a whole, and one from before a name was
     * added, or one that took a worker out to see its restarts, must not turn
     * a worker into a run.
     *
     * @var array<int, string>
     */
    protected array $neverARun = [
        'queue:work',
        'queue:listen',
        'horizon',
        'horizon:*',
        'schedule:run',
        'schedule:finish',
        'schedule:work',
        'octane:*',
        'reverb:*',
        'pulse:*',
        'vapor:work',
        'nightwatch:agent',
        'serve',
        'pail',
        'tinker',
        'larabug:*',
    ];

    public function __construct(
        protected readonly CommandBuffer $buffer,
        protected readonly MailListeners $mailListeners = new MailListeners(),
        protected readonly RunListeners $runListeners = new RunListeners(),
    ) {
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(CommandStarting::class, $this->onCommandStarting(...));
        $events->listen(CommandFinished::class, $this->onCommandFinished(...));
    }

    public function onCommandStarting(object $event): void
    {
        $this->guard(function () use ($event) {
            $command = (string) ($event->command ?? '');

            // Every command opens its mail, recorded or not: an ignored
            // command's mail is not ours to keep, and leaving it unclaimed
            // would hand it to whatever command or request runs this one.
            $mail = $this->mailListeners->open();

            // What an ignored command does is not ours to keep either, and
            // must not land on the command or the task that called it.
            if ($command === '' || $this->ignored($command)) {
                $this->stack[] = ['tracked' => false, 'mail' => $mail, 'run' => $this->runListeners->openWithoutRecording()];

                return;
            }

            // A command the scheduler runs in-process belongs to the schedule,
            // not to commands; an untracked frame keeps the finish handler's
            // stack balanced without recording it twice. It opens no run, so
            // what it does stays with the task that is running it.
            if (ScheduledTaskListeners::$inFlight > 0) {
                $this->stack[] = ['tracked' => false, 'mail' => $mail, 'run' => null];

                return;
            }

            // Each command is its own unit of work, so it gets its own trace,
            // the same as a queued job.
            TraceContext::reset();

            // Taken once, for both the command's duration and the offsets of
            // what it does. The run used to take its own a moment earlier, so
            // a call at the very end could start after the command had ended.
            $start = microtime(true);

            $this->stack[] = [
                'tracked' => true,
                'mail' => $mail,
                'run' => $this->neverARun($command)
                    ? $this->runListeners->openWithoutRecording()
                    : $this->runListeners->open($start),
                'command' => $command,
                'trace_id' => TraceContext::id(),
                'parent_trace_id' => TraceContext::parentId() ?? '',
                'started_at' => gmdate('Y-m-d H:i:s'),
                'start' => $start,
            ];
        });
    }

    public function onCommandFinished(object $event): void
    {
        $this->guard(function () use ($event) {
            if ($this->stack === []) {
                return;
            }

            $frame = array_pop($this->stack);

            $this->mailListeners->close($frame['mail']);

            if ($frame['run'] !== null) {
                $this->runListeners->close($frame['run']);
            }

            if (! $frame['tracked']) {
                return;
            }

            $this->buffer->add([
                'command' => $frame['command'],
                'exit_code' => (int) ($event->exitCode ?? 0),
                'duration_ms' => round((microtime(true) - $frame['start']) * 1000, 3),
                'memory_peak_kb' => (int) round(memory_get_peak_usage(true) / 1024),

                // The same id this command's log lines and exceptions carry.
                'trace_id' => $frame['trace_id'],
                'parent_trace_id' => $frame['parent_trace_id'],

                'arguments' => $this->arguments($event->input ?? null),

                // Only what this command sent itself: a job the command ran,
                // a queue worker's above all, carries its own.
                ...$frame['mail']->toArray(),

                // The queries, cache calls and outgoing calls it made, with
                // how many of each were left out. Not there at all for a
                // command that is never a run, or with recording switched off.
                ...$frame['run']->toArray(),

                'environment' => (string) config('app.env'),
                'release' => (string) config('larabug.project_version', ''),
                'host' => (string) gethostname(),
                'started_at' => $frame['started_at'],
            ]);
        });
    }

    protected function ignored(string $command): bool
    {
        return $this->matches($command, (array) config('larabug.commands.ignore', []));
    }

    protected function neverARun(string $command): bool
    {
        return $this->matches($command, $this->neverARun);
    }

    /**
     * @param  array<int, string>  $patterns
     */
    protected function matches(string $command, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (fnmatch($pattern, $command)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The arguments and options a command was given, as JSON, with sensitive
     * ones replaced by a marker. Guarded because the Symfony input getters
     * throw when the definition is not bound, and a command that could not be
     * detailed is still worth counting.
     */
    protected function arguments(mixed $input): string
    {
        if (! is_object($input)) {
            return '';
        }

        $redact = array_map(strtolower(...), (array) config('larabug.commands.redact', []));

        $bag = [];

        try {
            if (method_exists($input, 'getArguments')) {
                foreach ($input->getArguments() as $name => $value) {
                    // The command name is the record's own column, not an argument.
                    if ($name === 'command') {
                        continue;
                    }

                    $bag['arguments'][$name] = $this->redactValue((string) $name, $value, $redact);
                }
            }

            if (method_exists($input, 'getOptions')) {
                foreach ($input->getOptions() as $name => $value) {
                    $bag['options'][$name] = $this->redactValue((string) $name, $value, $redact);
                }
            }
        } catch (Throwable) {
            return '';
        }

        return (string) json_encode($bag);
    }

    /**
     * @param  array<int, string>  $redact  lowercased needles
     */
    protected function redactValue(string $name, mixed $value, array $redact): mixed
    {
        $lower = strtolower($name);

        foreach ($redact as $needle) {
            if ($needle !== '' && str_contains($lower, $needle)) {
                return '[redacted]';
            }
        }

        return $value;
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
