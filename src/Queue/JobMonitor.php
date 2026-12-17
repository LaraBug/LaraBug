<?php

namespace LaraBug\Queue;

use Throwable;
use LaraBug\Http\Client;
use LaraBug\Filters\DataFilter;
use LaraBug\Mail\ExecutionMail;
use Illuminate\Contracts\Queue\Job;
use LaraBug\Support\ExceptionGrouping;
use Illuminate\Support\Facades\Request;
use LaraBug\Support\ExceptionReporting;
use LaraBug\Filters\SensitiveRequestData;

class JobMonitor
{
    protected readonly Client $client;

    protected readonly array $config;

    protected readonly JobDataCollector $collector;

    protected readonly ?EventBuffer $buffer;

    public function __construct(Client $client, array $config)
    {
        $this->client = $client;
        $this->config = $config;
        $this->collector = new JobDataCollector($config);
        $this->buffer = new EventBuffer($client, $config);
    }

    public function trackJobStarted(Job $job, string $connectionName): void
    {
        if (! $this->shouldTrack($job)) {
            return;
        }

        // Recorded whether or not the processing record is sent, since the
        // record the attempt ends with carries them too.
        $this->collector->started($job);

        if (! ($this->config['jobs']['track_processing'] ?? false)) {
            return;
        }

        if (! $this->isSampled($job)) {
            return;
        }

        $data = $this->collector->collect($job, $connectionName, 'processing');

        $this->send($data);
    }

    public function trackJobCompleted(
        Job $job,
        string $connectionName,
        ?float $durationMs,
        ?int $memoryUsed,
        ExecutionMail $mail = new ExecutionMail(),
    ): void {
        try {
            if (! $this->shouldTrack($job)) {
                return;
            }

            if (! ($this->config['jobs']['track_completed'] ?? true)) {
                return;
            }

            if (! $this->isSampled($job)) {
                return;
            }

            $data = $this->collector->collect($job, $connectionName, 'completed', [
                'duration_ms' => $durationMs,
                'memory_usage' => $memoryUsed,
                ...$mail->toArray(),
                // What the mail on it is weighted by: a completed record stands in
                // for every job of its kind that sampling dropped.
                'sample_rate' => $this->isRetry($job) ? 1.0 : $this->sampleRate(),
            ]);

            $this->send($data);
        } finally {
            $this->collector->forget($job);
        }
    }

    /**
     * A job that released itself with $this->release() ends its attempt with
     * the same processed event as one that completed. It is never sampled out:
     * it says the job is back on the queue, and dropping it would leave the
     * attempt before it as the job's last known state.
     */
    public function trackJobReleasedItself(
        Job $job,
        string $connectionName,
        ?float $durationMs,
        ?int $memoryUsed,
        ExecutionMail $mail = new ExecutionMail(),
    ): void {
        try {
            if (! $this->shouldTrack($job)) {
                return;
            }

            $data = $this->collector->collect($job, $connectionName, 'released', [
                'duration_ms' => $durationMs,
                'memory_usage' => $memoryUsed,
                ...$mail->toArray(),
                'sample_rate' => 1.0,
            ]);

            $this->send($data);
        } finally {
            $this->collector->forget($job);
        }
    }

    public function trackJobFailed(
        Job $job,
        string $connectionName,
        Throwable $exception,
        ?float $durationMs,
        ExecutionMail $mail = new ExecutionMail(),
    ): void {
        try {
            if (! $this->shouldTrack($job)) {
                return;
            }

            if (! ($this->config['jobs']['track_failed'] ?? true)) {
                return;
            }

            $storage = [
                'SERVER' => [
                    'USER' => $_SERVER['USER'] ?? null,
                    'HTTP_USER_AGENT' => $_SERVER['HTTP_USER_AGENT'] ?? 'CLI',
                    'SERVER_PROTOCOL' => $_SERVER['SERVER_PROTOCOL'] ?? null,
                    'SERVER_SOFTWARE' => $_SERVER['SERVER_SOFTWARE'] ?? null,
                    'PHP_VERSION' => PHP_VERSION,
                ],
                'HEADERS' => $this->requestHeaders(),
            ];

            $data = $this->collector->collect($job, $connectionName, 'failed', [
                'duration_ms' => $durationMs,
                ...$this->failedWith($exception, $storage),
                ...$mail->toArray(),
                // A failure is never sampled out, so it stands for itself alone.
                'sample_rate' => 1.0,
            ]);

            $this->send($data);
        } finally {
            $this->collector->forget($job);
        }
    }

    /**
     * The exception a failed record carries, or nothing when the application
     * would not report it.
     *
     * The server opens an issue for the exception on a failed record, and that
     * record never passes through the application's exception handler. So an
     * exception the application excluded (`$dontReport`, `dontReportWhen()`,
     * `shouldReport()`, or this SDK's own `except` list) used to come in as an
     * issue anyway, once per failed job. Only the exception is left out: the
     * job still failed, and its status, attempts and duration say so.
     *
     * @param  array<string, mixed>  $storage
     * @return array{exception?: array<string, mixed>}
     */
    protected function failedWith(Throwable $exception, array $storage): array
    {
        if (! ExceptionReporting::wouldReport($exception)) {
            return [];
        }

        return [
            'exception' => [
                'class' => $exception::class,
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'error' => $exception->getTraceAsString(), // Stack trace goes in the error field
                'storage' => array_filter($storage), // Server/headers data goes in the storage field
                'environment' => config('app.env', 'production'),
                // The same code and fingerprint as the handler's report of
                // this exception, so both land in the same issue. A server
                // that predates either field ignores it.
                ...ExceptionGrouping::fields($exception),
            ],
        ];
    }

    /**
     * The headers of the HTTP request a job failed inside, such as one run on
     * the sync queue, filtered the way an exception report's are. A worker
     * serves no request, so it has none.
     *
     * Not getallheaders(): the CLI does not have it, and the polyfill that
     * stood in for it came with Guzzle 7 and is gone from Guzzle 8, which left
     * every failed job in a worker throwing instead of being recorded.
     *
     * @return array<string, mixed>
     */
    protected function requestHeaders(): array
    {
        if (app()->runningInConsole()) {
            return [];
        }

        return (new DataFilter($this->config['blacklist'] ?? []))->filterVariables(
            SensitiveRequestData::headers(Request::header(), '***')
        );
    }

    public function trackJobReleased(Job $job, ?int $backoff): void
    {
        $this->collector->released($job, $backoff);
    }

    public function forgetUnfinishedAttempts(): void
    {
        $this->collector->forgetAll();
    }

    protected function shouldTrack(Job $job): bool
    {
        if (! ($this->config['jobs']['track_jobs'] ?? true)) {
            return false;
        }

        // Don't track queue events while a regular exception capture is in flight —
        // prevents re-entering the send pipeline while LaraBug::handle() is using it.
        if (\LaraBug\LaraBug::isCapturing()) {
            return false;
        }

        $jobClass = $job->resolveName();

        // Hard-coded safety rail on top of the user-configurable ignore list: when
        // the SDK is dogfooded inside the LaraBug SaaS itself, the ingest queue jobs
        // must never ship themselves back to the server.
        if (is_string($jobClass) && (
            str_starts_with($jobClass, 'LaraBug\\')
            || str_starts_with($jobClass, 'Larabug\\')
        )) {
            return false;
        }

        foreach ($this->config['jobs']['ignore_jobs'] ?? [] as $ignoredJob) {
            if ($jobClass === $ignoredJob || is_subclass_of($jobClass, $ignoredJob)) {
                return false;
            }
        }

        $jobQueue = $job->getQueue();
        $onlyQueues = $this->config['jobs']['only_queues'] ?? [];
        $ignoreQueues = $this->config['jobs']['ignore_queues'] ?? [];

        if (! empty($onlyQueues) && ! in_array($jobQueue, $onlyQueues)) {
            return false;
        }

        if (in_array($jobQueue, $ignoreQueues)) {
            return false;
        }

        return true;
    }

    protected function send(array $data): void
    {
        try {
            if ($this->buffer) {
                $this->buffer->add($data);

                return;
            }

            // Fall back to direct sending if the buffer was never initialized.
            $payload = [
                'type' => 'queue_job',
                'project' => $this->config['project_key'],
                'job' => $data,
            ];

            $this->client->report($payload);
        } catch (Throwable $e) {
            // Silent fail — never break the user's jobs.
            $this->reportError($e);
        }
    }

    /**
     * Whether the processing and completed records of an attempt are sent.
     * It is decided by the job's uuid rather than a coin toss, so both are
     * kept or dropped together: a processing record whose completion was
     * dropped would stay the job's last state on the server.
     */
    protected function isSampled(Job $job): bool
    {
        // An earlier attempt may have been reported as released or as
        // processing, and only this attempt's record can replace it.
        if ($this->isRetry($job)) {
            return true;
        }

        $sampleRate = $this->sampleRate();

        if ($sampleRate >= 1.0) {
            return true;
        }

        if ($sampleRate <= 0.0) {
            return false;
        }

        return crc32($job->uuid() ?? spl_object_hash($job)) / 0xFFFFFFFF < $sampleRate;
    }

    protected function isRetry(Job $job): bool
    {
        return $job->attempts() > 1;
    }

    /**
     * The rate completed jobs are kept at, bounded the way it is applied: a
     * configured 2.0 keeps every job, which is a rate of one.
     */
    protected function sampleRate(): float
    {
        return min(1.0, max(0.0, (float) ($this->config['jobs']['sample_rate'] ?? 1.0)));
    }

    protected function reportError(Throwable $e): void
    {
        try {
            if ($this->config['jobs']['report_sdk_errors'] ?? false) {
                $this->client->report([
                    'type' => 'sdk_error',
                    'exception' => [
                        'class' => $e::class,
                        'message' => $e->getMessage(),
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                    ],
                ]);
            }
        } catch (Throwable $ignored) {
            // Never let error reporting break the app.
        }
    }

    /**
     * Manually flush the buffer (useful for testing or long-running processes).
     */
    public function flush(): void
    {
        $this->buffer?->flush();
    }

    public function flushIfDue(): void
    {
        $this->buffer?->flushIfDue();
    }
}
