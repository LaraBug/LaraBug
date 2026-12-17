<?php

namespace LaraBug\Http;

use Throwable;
use Carbon\Carbon;
use LaraBug\Support\Leftovers;
use GuzzleHttp\ClientInterface;
use LaraBug\Support\SdkVersion;
use LaraBug\Requests\Traceparent;
use LaraBug\Support\LimitBackoff;
use LaraBug\Queue\QueueDepthReport;
use Psr\Http\Message\ResponseInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;

class Client
{
    /** The epoch second until which this process sends nothing. */
    protected static int $pausedUntil = 0;

    protected static int $unreachablePause = 30;

    protected static int $maxPause = 600;

    public function __construct(
        protected readonly string $login,
        protected readonly string $project,
        protected ?ClientInterface $client = null,
    ) {
    }

    /**
     * No native signature on purpose: test doubles override this method
     * with a loose one.
     *
     * @param array<string, mixed> $exception
     * @return ResponseInterface|null
     */
    public function report($exception)
    {
        return $this->send(array_merge([
            'project' => $this->project,
            'additional' => [],
        ], $exception), [
            'allow_redirects' => [
                'max' => 5,
                'strict' => true,  // Preserve POST method on redirects
                'referer' => true,
                'protocols' => ['http', 'https'],
                'track_redirects' => false,
            ],
        ]);
    }

    /**
     * Report a batch of served HTTP requests.
     *
     * The same endpoint and envelope as everything else, told apart by type.
     * Each record carries the queries it ran inline, because they are one
     * execution: a request whose queries arrived separately could have half
     * of itself stored.
     *
     * @param  array<int, array<string, mixed>>  $records
     */
    public function reportRequests(array $records): ?ResponseInterface
    {
        return $this->send([
            'type' => 'requests_batch',
            'project' => $this->project,
            'requests' => $records,
            'count' => count($records),
        ], [
            // Shorter than a report's fifteen. This runs on shutdown while
            // the worker is still held, so our slowness is their capacity.
            'timeout' => 5,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $records
     */
    public function reportCommands(array $records): ?ResponseInterface
    {
        return $this->send([
            'type' => 'commands_batch',
            'project' => $this->project,
            'commands' => $records,
            'count' => count($records),
        ], ['timeout' => 5]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $records
     */
    public function reportScheduledTasks(array $records): ?ResponseInterface
    {
        return $this->send([
            'type' => 'scheduled_tasks_batch',
            'project' => $this->project,
            'scheduled_tasks' => $records,
            'count' => count($records),
        ], ['timeout' => 5]);
    }

    /**
     * Report how much was waiting on each queue, when the server asked or by hand.
     *
     * @param  array<int, array<string, mixed>>  $samples
     */
    public function reportQueueDepth(array $samples): ?ResponseInterface
    {
        return $this->send([
            'type' => 'queue_depth_batch',
            'project' => $this->project,
            'count' => count($samples),
            'samples' => $samples,
        ], [
            // This runs after a request or a job, and a server that has gone
            // away should not hold the worker behind it.
            'timeout' => 5,
        ]);
    }

    /**
     * Send a payload. Nothing is kept when the server fails to take it: the
     * package stores nothing in the application, on disk or in its cache.
     *
     * After a send that got no answer, or a slow one, or a 5xx that asked to
     * be left alone, this process sends nothing for a while, so a server in
     * trouble does not hold the worker on every send. Under PHP-FPM that is
     * the rest of the request. In a queue worker or under Octane, the pause
     * outlives it.
     *
     * Returns null when the server could not be reached, or when this
     * process is pausing and the payload was dropped.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $options
     */
    protected function send(array $payload, array $options = []): ?ResponseInterface
    {
        Leftovers::pruneOnceIfLeftBehind();

        if (static::isPaused()) {
            return null;
        }

        $startedAt = hrtime(true);

        try {
            $response = $this->postJson(json_encode($payload, JSON_THROW_ON_ERROR), $options);
        } catch (TransferException) {
            static::pause(static::$unreachablePause);

            return null;
        } catch (Throwable) {
            // Not the network but the payload or the client itself, an Error
            // as much as an Exception: nothing here may reach the application.
            return null;
        }

        $this->pauseAfter($response, (hrtime(true) - $startedAt) / 1_000_000_000);

        AskedSends::noteAnswer($response, $this);

        return $response;
    }

    /**
     * Send the lockfiles for a CVE scan, with the short timeout of telemetry:
     * this runs after a response, or inside composer install.
     *
     * @param  array<string, mixed>  $payload
     */
    public function reportLockfiles(array $payload): ?ResponseInterface
    {
        return $this->send(['project' => $this->project, 'additional' => [], ...$payload], ['timeout' => 5]);
    }

    /**
     * Whether there is a login key and a project key to send with. The server
     * refuses everything without them.
     */
    public function hasCredentials(): bool
    {
        return trim($this->login) !== '' && trim($this->project) !== '';
    }

    /**
     * Whether this process holds every send back for now.
     */
    public static function isPaused(): bool
    {
        return static::$pausedUntil > Carbon::now()->getTimestamp();
    }

    /**
     * @internal For tests, which share one process and its static state.
     */
    public static function resetPause(): void
    {
        static::$pausedUntil = 0;
    }

    /**
     * A 5xx with a Retry-After is honoured for up to ten minutes, since a
     * stray one must not hold this process back for longer. An answer that
     * took slow_answer seconds or longer counts as a server that could not
     * be reached.
     */
    protected function pauseAfter(ResponseInterface $response, float $seconds): void
    {
        if ($response->getStatusCode() >= 500) {
            $retryAfter = LimitBackoff::retryAfter($response);

            if ($retryAfter) {
                static::pause(min(static::$maxPause, $retryAfter));
            }
        }

        $slowAnswer = (float) config('larabug.slow_answer', 2);

        if ($slowAnswer > 0 && $seconds >= $slowAnswer) {
            static::pause(static::$unreachablePause);
        }
    }

    /**
     * Never shortens a pause already in place.
     */
    protected static function pause(int $seconds): void
    {
        static::$pausedUntil = max(static::$pausedUntil, Carbon::now()->getTimestamp() + $seconds);
    }

    /**
     * POST a JSON body, gzip compressed unless this process has learned that
     * the server cannot read gzip, and sent once more as it is when the
     * server could not read it.
     *
     * @param  array<string, mixed>  $options  Guzzle request options, the body aside.
     *
     * @throws TransferException When there is no answer at all.
     */
    protected function postJson(string $json, array $options): ResponseInterface
    {
        $compression = Compression::forConfiguredServer();

        $compressed = $compression->compress($json);

        if ($compressed !== null) {
            $response = $this->post(['body' => $compressed, ...$options], ['Content-Encoding' => 'gzip']);

            $compression->learnFrom($response, wasCompressed: true);

            if (! $compression->refusedCompressedBody($response)) {
                return $response;
            }
        }

        $response = $this->post(['body' => $json, ...$options]);

        $compression->learnFrom($response, wasCompressed: false);

        return $response;
    }

    /**
     * POST to the server. Answers with whatever the server answered, error
     * statuses included.
     *
     * @param  array<string, mixed>  $options  Guzzle request options, the body among them.
     * @param  array<string, string>  $headers  Sent beside the ones every request carries.
     *
     * @throws TransferException When there is no answer at all.
     */
    protected function post(array $options, array $headers = []): ResponseInterface
    {
        try {
            return $this->getGuzzleHttpClient()->request('POST', config('larabug.server'), [
                'headers' => [...$this->headers(), ...$headers],
                // Unset means verify, as it did on Guzzle 7. Guzzle 8 rejects a
                // null here, and with it every report.
                'verify' => config('larabug.verify_ssl') ?? true,
                ...$options,
            ]);
        } catch (RequestException $e) {
            // Guzzle 8 keeps getResponse() on ResponseException alone. A
            // RequestException without it never had an answer, as one whose
            // getResponse() is null did not on Guzzle 7.
            $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;

            if ($response === null) {
                throw $e;
            }

            return $response;
        }
    }

    /**
     * The traceparent is what lets the receiving end continue this execution's
     * story rather than start one of its own. Built per call, because its span
     * names this one request.
     *
     * Every send carries the SDK's version, and says whether it may be asked
     * for a queue depth sample.
     *
     * @return array<string, string>
     */
    protected function headers(): array
    {
        $headers = [
            'Authorization' => 'Bearer '.$this->login,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'User-Agent' => 'LaraBug-Package/'.SdkVersion::version(),
            'X-LaraBug-Sdk' => SdkVersion::header(),
            'traceparent' => Traceparent::forCurrentTrace(),
        ];

        // That the server may ask this process for a queue depth sample. See
        // QueueDepthReport and AskedSends.
        if (QueueDepthReport::canSample()) {
            $headers['X-LaraBug-Queue-Depth'] = '1';
        }

        return $headers;
    }

    public function getGuzzleHttpClient(): ClientInterface
    {
        return $this->client ??= new \GuzzleHttp\Client([
            'timeout' => 15,
            // Without one, a server that drops packets rather than refusing
            // them costs the whole timeout before a byte has been sent.
            'connect_timeout' => 3,
        ]);
    }

    public function setGuzzleHttpClient(ClientInterface $client): static
    {
        $this->client = $client;

        return $this;
    }
}
