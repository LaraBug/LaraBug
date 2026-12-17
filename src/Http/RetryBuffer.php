<?php

namespace LaraBug\Http;

use Throwable;
use LaraBug\Support\LimitBackoff;
use Psr\Http\Message\ResponseInterface;
use GuzzleHttp\Exception\TransferException;

/**
 * Events the server could not take, kept on local disk until it can.
 *
 * A 5xx or a server that cannot be reached is usually a deploy, maintenance
 * mode or an outage on LaraBug's side, and it passes. Rather than drop what
 * was being sent, the Client writes it here and it goes out again on the next
 * send that succeeds, or from `larabug:flush` on the scheduler.
 *
 * One file per event, written to a temporary name and renamed into place, so
 * a reader never sees half of one and writers from several processes never
 * need a lock. The name starts with the time it was written, which is both
 * the order events are sent back in and how old one is.
 *
 * What is written is exactly the payload that was about to go over the wire,
 * so it has already been through every filter the SDK applies. The request's
 * headers, the login key among them, are never written.
 *
 * Bounded by count, total size and age. Past the age bound an event goes.
 * Past the count or size bound the oldest telemetry goes first and the oldest
 * exception after it, so an outage's worth of request and log batches cannot
 * push out the exceptions that happened during it. The stream is in the file
 * name, so trimming never has to read an event.
 *
 * It is also what keeps a server in trouble from holding the application's
 * workers. A send holds its worker until the server has answered, after the
 * response under PHP-FPM but with the worker still taken, so a server that
 * takes seconds to answer takes the pool with it. After a send that got no
 * answer, or a slow one, every process keeps its events here without sending
 * for a while, and once that has passed a single process finds out whether
 * the server is back while the others carry on keeping theirs.
 *
 * Nothing in here may reach the application. Every public method swallows
 * whatever goes wrong: a buffer that cannot be written loses the event, which
 * is what happened before it existed.
 */
class RetryBuffer
{
    /**
     * Set while this process is flushing, so a send made by the flush cannot
     * start another one inside it.
     */
    protected static bool $flushing = false;

    /** Set once a flush is waiting for this process to shut down. */
    protected static bool $flushOnShutdown = false;

    /**
     * Payload types never kept. A CVE scan is sent again as soon as the
     * lockfile's hash has not landed, and a queue depth sample is measured
     * again every minute: an old copy of either is worth less than a new one.
     *
     * @var array<int, string>
     */
    protected static array $unbufferedTypes = ['cve_scan', 'queue_depth_batch'];

    /**
     * The name of a kept event: when it was written, a random part, and the
     * stream it counts against. Only files named like this are ever read or
     * removed, so a buffer pointed at a directory that holds anything else
     * leaves that alone.
     */
    protected static string $entry = '/^\d{10}\.\d{6}-[0-9a-f]{8}(-(issues|telemetry))?\.json$/';

    /** An event being written, and a pause being written. */
    protected static string $temporaryFile = '/^(\d{10}\.\d{6}-[0-9a-f]{8}(-(issues|telemetry))?|\.retry-after\.[0-9a-f]{8})\.tmp$/';

    public function __construct(
        protected readonly string $path,
        protected readonly int $maxEvents = 500,
        protected readonly int $maxBytes = 5 * 1024 * 1024,
        protected readonly int $maxAge = 86400,
        protected readonly int $maxPause = 600,
        protected readonly int $unreachablePause = 30,
        protected readonly float $slowAnswer = 2.0,
    ) {
    }

    /**
     * The buffer the configuration describes, or null when it is switched off
     * or cannot be described at all.
     */
    public static function fromConfig(): ?self
    {
        try {
            if (! filter_var(config('larabug.retry_buffer.enabled', true), FILTER_VALIDATE_BOOL)) {
                return null;
            }

            return static::asConfigured();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The buffer at the configured path, or another, bounded as configured
     * whether or not it is switched on. For pruning what a buffer left.
     */
    public static function asConfigured(?string $path = null): self
    {
        $config = (array) config('larabug.retry_buffer', []);

        return new self(
            $path ?? static::configuredPath(),
            max(1, (int) ($config['max_events'] ?? 500)),
            max(1, (int) ($config['max_bytes'] ?? 5 * 1024 * 1024)),
            max(1, (int) ($config['max_age'] ?? 86400)),
            slowAnswer: max(0.0, (float) ($config['slow_answer'] ?? 2)),
        );
    }

    public static function configuredPath(): string
    {
        $path = (string) config('larabug.retry_buffer.path', '');

        return rtrim($path === '' ? static::defaultPath() : $path, '/\\');
    }

    public static function defaultPath(): string
    {
        return storage_path('larabug/retry-buffer');
    }

    /**
     * Would this payload be kept if it could not be sent?
     *
     * @param  array<string, mixed>  $payload
     */
    public function accepts(array $payload): bool
    {
        return ! in_array($payload['type'] ?? null, static::$unbufferedTypes, true);
    }

    /**
     * Called before a send. When a pause has run out, nothing says yet that
     * the server is better, and every process that sends now would hold its
     * worker until it had found out for itself. So the one that gets here
     * first puts the pause back for the others and is the only one to send.
     * handle() lifts it again as soon as the server answers in good time.
     *
     * Two processes arriving in the same instant both send. That is two
     * workers rather than all of them.
     *
     * Returns whether this send is that probe.
     */
    public function holdOthersBackWhileProbing(): bool
    {
        try {
            $pausedUntil = $this->pausedUntil();

            if ($pausedUntil === 0 || $pausedUntil > time()) {
                return false;
            }

            $this->pause($this->unreachablePause);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Decide what a send's outcome means for the buffer: keep the payload when
     * the server failed, flush what is waiting when it answered.
     *
     * @param  array<string, mixed>  $payload
     * @param  float  $seconds  How long the server took to answer.
     * @param  bool  $probing  Whether this send held the others back, see holdOthersBackWhileProbing().
     */
    public function handle(array $payload, ?ResponseInterface $response, Client $client, float $seconds = 0.0, bool $probing = false): void
    {
        try {
            $status = $response?->getStatusCode();

            if ($status === null) {
                if ($this->accepts($payload)) {
                    $this->keep($payload);
                }

                $this->pause($this->unreachablePause);

                return;
            }

            if ($status >= 500) {
                if ($this->accepts($payload)) {
                    $this->keep($payload);
                }

                $this->pauseFor($response);

                if ($this->isSlow($seconds)) {
                    $this->pause($this->unreachablePause);
                }

                return;
            }

            // It answered, and this event has landed, but every send is
            // holding a worker for this long. Treated as a server that cannot
            // be reached: nothing is sent until the pause has passed.
            if ($this->isSlow($seconds)) {
                $this->pause($this->unreachablePause);

                return;
            }

            if ($status >= 200 && $status < 300) {
                $this->resume();

                $this->flushSoon($client);

                return;
            }

            // A refusal in good time is still a server that answers. The pause
            // this send put back for the others has nothing left to wait for.
            if ($probing) {
                $this->resume();
            }
        } catch (Throwable) {
            //
        }
    }

    /**
     * Write one payload to the buffer, then trim the buffer to its bounds.
     *
     * @param  array<string, mixed>  $payload
     */
    public function keep(array $payload): void
    {
        try {
            // Encoded the way Guzzle encoded it, so the flush sends the bytes
            // the server failed to take.
            $json = json_encode($payload);

            // One event bigger than the whole buffer would push out everything
            // else and then itself.
            if ($json === false || strlen($json) > $this->maxBytes) {
                return;
            }

            if (! $this->ensureDirectoryExists()) {
                return;
            }

            $now = microtime(true);
            $seconds = (int) $now;
            $microseconds = (int) (($now - $seconds) * 1_000_000);
            $name = sprintf(
                '%s/%010d.%06d-%s-%s',
                $this->path,
                $seconds,
                $microseconds,
                bin2hex(random_bytes(4)),
                $this->streamOf($payload),
            );

            // A prune may have removed the directory once it was empty, in
            // the moment between making sure it exists and writing to it.
            if (! $this->write("{$name}.tmp", $json) && ! ($this->ensureDirectoryExists() && $this->write("{$name}.tmp", $json))) {
                return;
            }

            if (! @rename("{$name}.tmp", "{$name}.json")) {
                @unlink("{$name}.tmp");

                return;
            }

            $this->trim();
        } catch (Throwable) {
            //
        }
    }

    /**
     * Send what is waiting, oldest first, and remove each event the server
     * accepts.
     *
     * Holds an exclusive lock on the buffer for as long as it runs. A second
     * process that tries meanwhile does nothing rather than wait, so an event
     * is never sent by both.
     *
     * Stops at the first 5xx or unreachable server, keeping that event and
     * everything after it, and at a 429. A 402 drops the event it refused, the
     * way the stream's own sender would have, and so does any other 4xx.
     */
    public function flush(Client $client, ?int $limit = null): FlushResult
    {
        if (static::$flushing) {
            return new FlushResult(remaining: $this->count(), stoppedBy: FlushStop::Locked);
        }

        try {
            if ($this->isPaused()) {
                $this->trim();

                return new FlushResult(remaining: $this->count(), stoppedBy: FlushStop::Paused);
            }

            if ($this->entries() === []) {
                return new FlushResult();
            }

            $lock = @fopen("{$this->path}/.lock", 'c');

            if ($lock === false) {
                return new FlushResult(remaining: $this->count(), stoppedBy: FlushStop::Locked);
            }
        } catch (Throwable) {
            return new FlushResult();
        }

        static::$flushing = true;

        try {
            if (! @flock($lock, LOCK_EX | LOCK_NB)) {
                return new FlushResult(remaining: $this->count(), stoppedBy: FlushStop::Locked);
            }

            $result = $this->sendEntries($client, $limit);

            $this->trim();

            return $result;
        } catch (Throwable) {
            return new FlushResult(remaining: $this->count());
        } finally {
            static::$flushing = false;

            try {
                @flock($lock, LOCK_UN);
                @fclose($lock);
            } catch (Throwable) {
                //
            }
        }
    }

    public function count(): int
    {
        return count($this->entries());
    }

    public function hasEntries(): bool
    {
        return $this->entries() !== [];
    }

    /**
     * Has the server asked, with a Retry-After on a 5xx, not to be sent
     * anything until a moment that has not come yet?
     */
    public function isPaused(): bool
    {
        return $this->pausedUntil() > time();
    }

    /**
     * The epoch second the server asked to be left alone until, 0 when it did
     * not ask.
     */
    public function pausedUntil(): int
    {
        try {
            $file = "{$this->path}/.retry-after";

            if (! is_file($file)) {
                return 0;
            }

            return (int) @file_get_contents($file);
        } catch (Throwable) {
            return 0;
        }
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * @internal For tests, which share one process and its static state.
     */
    public static function reset(): void
    {
        static::$flushing = false;
        static::$flushOnShutdown = false;
    }

    protected function sendEntries(Client $client, ?int $limit): FlushResult
    {
        $sent = 0;
        $discarded = 0;
        $attempts = 0;
        $stoppedBy = null;
        $oldestKept = time() - $this->maxAge;

        // Listed again under the lock: a flush that just finished may have
        // emptied what was there when we looked.
        foreach ($this->entries() as $file) {
            if ($limit !== null && $attempts >= $limit) {
                $stoppedBy = FlushStop::Limit;

                break;
            }

            if ($this->writtenAt($file) < $oldestKept) {
                @unlink($file);
                $discarded++;

                continue;
            }

            $json = @file_get_contents($file);

            // Pruned by a writer since it was listed.
            if ($json === false) {
                continue;
            }

            $payload = json_decode($json, true);

            if (! is_array($payload)) {
                @unlink($file);
                $discarded++;

                continue;
            }

            $stream = $this->streamOf($payload);

            // That stream is held back in this process. The event waits for
            // the window to pass, and the other stream carries on.
            if (! LimitBackoff::allows($stream)) {
                continue;
            }

            $attempts++;

            $startedAt = hrtime(true);

            try {
                $response = $client->resend($json);
            } catch (TransferException) {
                $this->pause($this->unreachablePause);
                $stoppedBy = FlushStop::Unreachable;

                break;
            } catch (Throwable) {
                // Not the network: something in this event cannot be sent at
                // all, and trying it again would stop every flush behind it.
                @unlink($file);
                $discarded++;

                continue;
            }

            $status = $response->getStatusCode();

            if ($status >= 500) {
                $this->pauseFor($response);
                $stoppedBy = FlushStop::ServerError;

                break;
            }

            if (LimitBackoff::record($response, $stream) && LimitBackoff::isRateLimitResponse($response)) {
                $stoppedBy = FlushStop::RateLimited;

                break;
            }

            @unlink($file);

            if ($status >= 200 && $status < 300) {
                $sent++;
            } else {
                $discarded++;
            }

            // This one landed, but fifty more at this pace would hold the
            // worker for minutes. The rest waits for the server to recover.
            if ($this->isSlow((hrtime(true) - $startedAt) / 1_000_000_000)) {
                $this->pause($this->unreachablePause);
                $stoppedBy = FlushStop::Slow;

                break;
            }
        }

        return new FlushResult($sent, $discarded, $this->count(), $stoppedBy);
    }

    /**
     * Flush once the server has answered again, without making anyone wait.
     *
     * A console process (a queue worker, a command, the scheduler) has nobody
     * waiting on it, so it sends a few right away. A web request leaves it to
     * shutdown, which PHP-FPM runs after the response has gone out. Under
     * Octane that is when the worker stops, and the scheduler's flush gets
     * there first.
     */
    protected function flushSoon(Client $client): void
    {
        if (static::$flushing) {
            return;
        }

        if (! $this->hasEntries()) {
            return;
        }

        if (app()->runningInConsole()) {
            $this->flush($client, 50);

            return;
        }

        if (static::$flushOnShutdown) {
            return;
        }

        static::$flushOnShutdown = true;

        register_shutdown_function(function () use ($client) {
            static::$flushOnShutdown = false;

            $this->flush($client, 50);
        });
    }

    /**
     * Note how long a server that answered with a 5xx asked to be left alone,
     * so that no process sends it anything until then. Capped, because a stray
     * Retry-After must not hold back every event for the rest of the day.
     */
    protected function pauseFor(?ResponseInterface $response): void
    {
        if ($response === null) {
            return;
        }

        $seconds = LimitBackoff::retryAfter($response);

        if (! $seconds) {
            return;
        }

        $this->pause(min($this->maxPause, $seconds));
    }

    /**
     * Hold every send that the buffer would keep for this many seconds, in
     * every process. A server that cannot be reached would otherwise cost each
     * of them a timeout of its own, up to fifteen seconds for an exception,
     * where now the first one pays it and the rest go straight to the buffer.
     *
     * Never shortens a pause already in place: an unreachable server noticed
     * by a CVE scan must not cut short the wait a Retry-After asked for.
     */
    protected function pause(int $seconds): void
    {
        if (! $this->ensureDirectoryExists()) {
            return;
        }

        $until = time() + $seconds;

        if ($until <= $this->pausedUntil()) {
            return;
        }

        LocalFiles::write("{$this->path}/.retry-after", (string) $until);
    }

    protected function isSlow(float $seconds): bool
    {
        return $this->slowAnswer > 0 && $seconds >= $this->slowAnswer;
    }

    protected function resume(): void
    {
        if (! is_file("{$this->path}/.retry-after")) {
            return;
        }

        @unlink("{$this->path}/.retry-after");
    }

    /**
     * Remove what the buffer no longer needs, see LocalFiles::prune().
     *
     * Past its bounds, and the temporary files of writers that stopped. A
     * pause that ran out more than an hour ago, which nothing will lift once
     * nothing is sent anymore, while one that ran out moments ago is what
     * lets a single process find out whether the server is back. The lock,
     * once there is nothing left to flush and nobody is flushing. And the
     * directory, once that leaves it empty.
     *
     * @param  bool  $everything  Every kept event too, and every temporary file.
     * @param  bool  $isAbandoned  Nothing will send from this buffer again: it is switched off, or no longer configured.
     * @return array<string, string> Path => why it goes.
     */
    public function prune(bool $everything = false, bool $dryRun = false, bool $isAbandoned = false): array
    {
        try {
            if (! is_dir($this->path)) {
                return [];
            }

            $removed = [];

            if ($everything || $isAbandoned) {
                $reason = $everything
                    ? 'kept event, removed with --all'
                    : 'kept event in a retry buffer that is switched off or no longer configured';

                foreach ($this->entries() as $file) {
                    LocalFiles::remove($file, $reason, $dryRun, $removed);
                }
            }

            $removed += $this->trim($dryRun, $everything);

            if (is_file("{$this->path}/.retry-after")) {
                $reason = match (true) {
                    $everything => 'pause, removed with --all',
                    $isAbandoned => 'pause of a retry buffer that is switched off or no longer configured',
                    $this->pausedUntil() < time() - 3600 => 'pause that ran out more than an hour ago',
                    default => null,
                };

                if ($reason !== null) {
                    LocalFiles::remove("{$this->path}/.retry-after", $reason, $dryRun, $removed);
                }
            }

            $removed += $this->pruneLock($dryRun, array_diff($this->entries(), array_keys($removed)) === []);

            if (! $dryRun) {
                @rmdir($this->path);
            }

            return $removed;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Remove what is past its age, then the oldest until the buffer is within
     * its count and its size again, then temporary files left by a process
     * that died while writing once they are an hour old.
     *
     * @param  bool  $allTemporaryFiles  Of any age, a writer's that is still running included.
     * @return array<string, string> Path => why it goes.
     */
    protected function trim(bool $dryRun = false, bool $allTemporaryFiles = false): array
    {
        $removed = [];
        $oldestKept = time() - $this->maxAge;
        $sizes = [];

        foreach ($this->entries() as $file) {
            if ($this->writtenAt($file) < $oldestKept) {
                LocalFiles::remove($file, 'kept event past the age bound', $dryRun, $removed);

                continue;
            }

            $sizes[$file] = (int) @filesize($file);
        }

        $count = count($sizes);
        $bytes = array_sum($sizes);

        $telemetry = array_filter($sizes, fn (string $file) => str_ends_with($file, '-'.LimitBackoff::TELEMETRY.'.json'), ARRAY_FILTER_USE_KEY);
        $issues = array_diff_key($sizes, $telemetry);

        foreach ($telemetry + $issues as $file => $size) {
            if ($count <= $this->maxEvents && $bytes <= $this->maxBytes) {
                break;
            }

            LocalFiles::remove($file, 'kept event past the count or size bound', $dryRun, $removed);
            $count--;
            $bytes -= $size;
        }

        foreach (LocalFiles::temporaryFiles($this->path, static::$temporaryFile, $allTemporaryFiles) as $temporary) {
            LocalFiles::remove($temporary, 'temporary file of a write that never finished', $dryRun, $removed);
        }

        return $removed;
    }

    /**
     * The lock goes only while it can be taken, so never from under a flush.
     *
     * @return array<string, string>
     */
    protected function pruneLock(bool $dryRun, bool $bufferIsEmpty): array
    {
        $path = "{$this->path}/.lock";

        if (! $bufferIsEmpty || ! is_file($path)) {
            return [];
        }

        $lock = @fopen($path, 'c');

        if ($lock === false) {
            return [];
        }

        $removed = [];

        try {
            if (@flock($lock, LOCK_EX | LOCK_NB)) {
                LocalFiles::remove($path, 'lock of a buffer with nothing left to send', $dryRun, $removed);
            }
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }

        return $removed;
    }

    /**
     * Every event in the buffer, oldest first.
     *
     * @return array<int, string>
     */
    protected function entries(): array
    {
        try {
            $files = array_values(array_filter(
                @glob("{$this->path}/*.json") ?: [],
                fn (string $file) => preg_match(static::$entry, basename($file)) === 1,
            ));

            sort($files, SORT_STRING);

            return $files;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Which limit an event counts against: exceptions are sent without a
     * type, every telemetry batch names one.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function streamOf(array $payload): string
    {
        return isset($payload['type']) ? LimitBackoff::TELEMETRY : LimitBackoff::ISSUES;
    }

    protected function writtenAt(string $file): int
    {
        return (int) basename($file);
    }

    protected function write(string $path, string $contents): bool
    {
        if (@file_put_contents($path, $contents) !== false) {
            return true;
        }

        @unlink($path);

        return false;
    }

    protected function ensureDirectoryExists(): bool
    {
        if (is_dir($this->path)) {
            return true;
        }

        return @mkdir($this->path, 0775, true) || is_dir($this->path);
    }
}
