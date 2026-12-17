<?php

declare(strict_types=1);

namespace LaraBug;

use Closure;
use Throwable;
use Carbon\Carbon;
use LaraBug\Http\Client;
use LaraBug\Filters\DataFilter;
use LaraBug\Support\Credentials;
use LaraBug\Concerns\Larabugable;
use LaraBug\Support\LimitBackoff;
use LaraBug\Requests\TraceContext;
use Illuminate\Support\Facades\App;
use LaraBug\Requests\RequestMonitor;
use LaraBug\Livewire\LivewireContext;
use Illuminate\Foundation\Application;
use LaraBug\Support\ExceptionGrouping;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Session;
use Psr\Http\Message\ResponseInterface;
use LaraBug\Filters\SensitiveRequestData;

class LaraBug
{
    private readonly Client $client;

    private readonly DataFilter $dataFilter;

    private ?string $lastExceptionId = null;

    /** @var array<string, mixed> */
    private static array $customContext = [];

    /**
     * Re-entry guard. Set while handle() is executing so any exception
     * thrown *inside* the capture path (HTTP errors, serialization, etc.)
     * can't recursively trigger another capture and blow the stack.
     */
    private static bool $capturing = false;

    /** @var array<string, int> Exception key => the epoch second its sleep ends, oldest first. */
    private static array $sleepingUntil = [];

    private static int $maxSleeping = 1000;

    /** @var array<string, array{count: int, report: array<string, mixed>|null}> Exception key => repeats held back by the sleep window, oldest first. */
    private static array $heldBack = [];

    private static int $maxHeldBackReports = 50;

    private static bool $flushesOnShutdown = false;

    /** Set while the exception handler's capture, which is sampled, runs. */
    private static bool $sampled = false;

    /** @var (Closure(array<string, mixed>, Throwable): (array<string, mixed>|null))|null */
    private static ?Closure $reportFilter = null;

    public function __construct(Client $client)
    {
        $this->client = $client;
        $this->dataFilter = new DataFilter(config('larabug.blacklist', []));
    }

    /**
     * Set custom context data that will be sent with the next exception.
     *
     * @param array<string, mixed> $context
     */
    public static function context(array $context): void
    {
        self::$customContext = array_merge(self::$customContext, $context);
    }

    public static function clearContext(): void
    {
        self::$customContext = [];
    }

    /**
     * Decide how exceptions are grouped into issues. The callback receives
     * the throwable and returns a fingerprint, or null to leave the grouping
     * to LaraBug. An exception that implements Fingerprintable answers for
     * itself first. Pass null to remove the callback.
     *
     * @param (callable(Throwable): ?string)|null $callback
     */
    public static function fingerprintUsing(?callable $callback): void
    {
        ExceptionGrouping::fingerprintUsing($callback);
    }

    /**
     * Change or drop an exception report before it is sent. The callback
     * receives the report and the throwable, and returns the report to send,
     * or null to send nothing. A callback that throws sends nothing either: a
     * filter that is there to remove something must not let it through by
     * failing. Pass null to remove the callback.
     *
     * @param (callable(array<string, mixed>, Throwable): (array<string, mixed>|null))|null $callback
     */
    public static function filterReportsUsing(?callable $callback): void
    {
        self::$reportFilter = $callback === null ? null : Closure::fromCallable($callback);
    }

    /**
     * @param  array<string, mixed>  $customData
     */
    public function handle(Throwable $exception, string $fileType = 'php', array $customData = []): mixed
    {
        // Drop any capture that re-enters while another capture is still in flight.
        // Without this, an error thrown inside logError() would be caught by
        // Laravel's handler and fed back into handle(), looping forever.
        if (self::$capturing) {
            return false;
        }

        self::$capturing = true;

        // Taken before anything else, so it is the moment of capture, however
        // long the report then takes to reach the server.
        $occurredAt = Carbon::now('UTC')->format('Y-m-d\TH:i:s.uP');

        try {
            if ($this->isSkipEnvironment()) {
                return false;
            }

            // Without both keys the server refuses the report, after the
            // application has waited for it to say so.
            if (! Credentials::fromConfig(app('config'))->isComplete()) {
                return false;
            }

            $data = $this->getExceptionData($exception);

            if ($this->isSkipException($data['class'])) {
                return false;
            }

            if ($fileType == 'javascript') {
                $data['fullUrl'] = $customData['url'];
                $data['file'] = $customData['file'];
                $data['file_type'] = $fileType;
                $data['error'] = $customData['message'];
                $data['exception'] = $customData['stack'];
                $data['line'] = $customData['line'];
                $data['class'] = null;

                // A browser error's file is a URL on the visitor's machine, not
                // a path on this server, so there is no source here to quote.
                // Reading it would hand anyone who can post a report the
                // contents of a local file, or a fetch of any URL they name.
                // The browser sends its own stack, which is in `exception`.
                $data['executor'] = [];

                // The frames collected above walked the PHP wrapper's trace,
                // which says nothing about where the JavaScript error was.
                $data['frames'] = [];
            }

            // Taken once a browser error's own file, line and stack are in, and
            // the same for the check and for the window it starts. They used
            // to be taken before and after, so a browser error never slept.
            $key = $this->createExceptionString($data);

            // A browser error arrives wrapped in an ErrorException made up for
            // it, which says nothing about the error a code or a fingerprint
            // could be taken from, so only a PHP exception is given them. A
            // server that predates either field ignores it, so nothing is
            // negotiated.
            if ($fileType !== 'javascript') {
                $data = [...$data, ...ExceptionGrouping::fields($exception)];
            }

            // The application's own filter sees the report before anything is
            // decided about it, so a repeat held back by the sleep window is
            // the filtered report too, and a dropped one starts no window.
            $report = self::$reportFilter === null ? $data : (self::$reportFilter)($data, $exception);

            if (! is_array($report)) {
                return false;
            }

            $data = $report;

            $sampleRate = $this->sampleRateOfThisCapture();

            // A repeat within the sleep window is counted rather than sent,
            // and the count goes out with the next report of it, or at the end
            // of the request, job or process.
            if ($this->isSleeping($key)) {
                $this->holdBack($key, $data, $occurredAt, $sampleRate);

                return false;
            }

            // The request being served, if there is one, learns that it threw.
            // Read from the container rather than injected: this class is
            // resolved in applications with request monitoring switched off,
            // where the monitor is never bound at all.
            $this->tellTheRequestMonitor();

            $repeats = 1 + $this->takeHeldBack($key);

            if ($repeats > 1) {
                $data['repeats'] = $repeats;
            }

            if ($sampleRate !== null) {
                $data['sample_rate'] = $sampleRate;
            }

            $rawResponse = $this->logError($data, $occurredAt);

            if (! $rawResponse) {
                return false;
            }

            $response = json_decode($rawResponse->getBody()->getContents());

            if (isset($response->id)) {
                $this->setLastExceptionId($response->id);
            }

            $this->sleep($key);

            return $response;
        } catch (Throwable $inner) {
            // Anything that blows up inside capture must NOT re-enter Laravel's
            // exception handler — that would loop back into this method. Swallow
            // to stderr and let the outer process keep going.
            error_log('[LaraBug] capture failed: '.$inner->getMessage());

            return false;
        } finally {
            self::$capturing = false;
        }
    }

    /**
     * @internal Used by tests and the queue tracking path to check whether
     * a capture is currently in flight.
     */
    public static function isCapturing(): bool
    {
        return self::$capturing;
    }

    public function isSkipEnvironment(): bool
    {
        if (count(config('larabug.environments', [])) == 0) {
            return true;
        }

        if (in_array(App::environment(), config('larabug.environments', []))) {
            return false;
        }

        return true;
    }

    private function setLastExceptionId(?string $id): void
    {
        $this->lastExceptionId = $id;
    }

    /**
     * Get the last exception id given to us by the larabug API.
     */
    public function getLastExceptionId(): ?string
    {
        return $this->lastExceptionId;
    }

    /**
     * Count this exception against the request that caused it, and stamp the
     * shared trace id onto the report.
     *
     * Wrapped whole: an application with request monitoring off has no monitor
     * bound, and a failure to record a count must never stop an exception being
     * reported.
     */
    protected function tellTheRequestMonitor(): void
    {
        try {
            if (! config('larabug.requests.track_requests', false)) {
                return;
            }

            app(RequestMonitor::class)->recordException();
        } catch (Throwable) {
            //
        }
    }

    /** @return array<string, mixed> */
    public function getExceptionData(Throwable $exception): array
    {
        $data = [];

        $data['environment'] = App::environment();
        $data['host'] = Request::server('SERVER_NAME');
        $data['method'] = Request::method();
        $data['fullUrl'] = Request::fullUrl();
        $data['exception'] = $exception->getMessage();
        $data['error'] = $exception->getTraceAsString();
        $data['line'] = $exception->getLine();
        $data['file'] = $exception->getFile();
        $data['class'] = $exception::class;
        $data['release'] = config('larabug.release', null);
        $data['storage'] = [
            'SERVER' => [
                'USER' => Request::server('USER'),
                'HTTP_USER_AGENT' => Request::server('HTTP_USER_AGENT'),
                'SERVER_PROTOCOL' => Request::server('SERVER_PROTOCOL'),
                'SERVER_SOFTWARE' => Request::server('SERVER_SOFTWARE'),
                'PHP_VERSION' => PHP_VERSION,
            ],
            'OLD' => $this->filterVariables(Request::hasSession() ? Request::old() : []),
            // The session and "remember me" cookies, and the headers that
            // carry them or a key, are someone's login: never sent.
            'COOKIE' => $this->filterVariables(SensitiveRequestData::cookies(Request::cookie(), '***')),
            'SESSION' => $this->filterVariables(Request::hasSession() ? Session::all() : []),
            'HEADERS' => $this->filterVariables(SensitiveRequestData::headers(Request::header(), '***')),
            'PARAMETERS' => $this->filterVariables($this->filterParameterValues(Request::all())),
        ];

        $data['storage'] = array_filter($data['storage']);

        $count = (int) config('larabug.lines_count');

        if ($count > 50) {
            $count = 12;
        }

        $lines = @file($data['file']);
        $data['executor'] = [];

        if ($lines !== false && count($lines) < $count) {
            $count = count($lines) - $data['line'];
        }

        if ($lines !== false) {
            for ($i = -1 * abs($count); $i <= abs($count); $i++) {
                $data['executor'][] = $this->getLineInfo($lines, $data['line'], $i);
            }
            $data['executor'] = array_filter($data['executor']);
        }

        $data['frames'] = $this->getExceptionFrames($exception);

        $data['project_version'] = config('larabug.project_version', null);

        // An exception thrown while serving a tracked request carries that
        // request's id (the middleware set it before routing), which is what
        // lets the server join the failed request to the issue it caused.
        // Outside a tracked request this is a fresh id no request shares.
        $data['trace_id'] = TraceContext::id();

        // The execution that caused this one, when there was one: the request
        // that dispatched this job, or the application that called this one.
        $data['parent_trace_id'] = TraceContext::parentId() ?? '';

        // A Livewire update posts to the same endpoint whatever component it
        // addresses, so the url and the route above say almost nothing about
        // what failed. This is the part that does.
        $livewire = $this->getLivewireData();

        if ($livewire !== []) {
            $data['livewire'] = $livewire;
        }

        if (! empty(self::$customContext)) {
            $data['custom_data'] = self::$customContext;
            self::$customContext = [];
        }

        // to make symfony exception more readable
        if ($data['class'] == 'Symfony\Component\Debug\Exception\FatalErrorException') {
            preg_match("~^(.+)' in ~", $data['exception'], $matches);
            if (isset($matches[1])) {
                $data['exception'] = $matches[1];
            }
        }

        return $data;
    }

    /**
     * The Livewire component this execution was working on, already scrubbed
     * by the context that collected it. Empty in an application without
     * Livewire, and on every request that did not touch a component.
     *
     * Wrapped whole for the same reason the request monitor call is: a failure
     * to describe a component must never stop an exception being reported.
     *
     * @return array<string, mixed>
     */
    protected function getLivewireData(): array
    {
        try {
            if (! config('larabug.livewire.track_livewire', true)) {
                return [];
            }

            return app(LivewireContext::class)->toArray();
        } catch (Throwable) {
            return [];
        }
    }

    public function filterParameterValues(array $parameters): array
    {
        return $this->dataFilter->filterParameterValues($parameters);
    }

    public function shouldParameterValueBeFiltered(mixed $value): bool
    {
        return $this->dataFilter->shouldParameterValueBeFiltered($value);
    }

    public function filterVariables(mixed $variables): array
    {
        return $this->dataFilter->filterVariables($variables);
    }

    /**
     * The stack as structured frames, each with a window of source around its
     * line, the way Sentry and Flare capture one. The throw site leads, since
     * getTrace() does not include it.
     *
     * Bounded twice: frame_lines_count lines of source either side of a
     * frame's line, and source for at most max_code_frames frames. Deeper
     * frames keep their file, line and function so the trace stays whole.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getExceptionFrames(Throwable $exception): array
    {
        $lineCount = (int) config('larabug.frame_lines_count', 5);

        if ($lineCount > 25) {
            $lineCount = 5;
        }

        $maxCodeFrames = (int) config('larabug.max_code_frames', 20);

        $frames = [[
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'function' => null,
            'class' => null,
            'type' => null,
        ]];

        foreach ($exception->getTrace() as $trace) {
            $frames[] = [
                'file' => $trace['file'] ?? null,
                'line' => $trace['line'] ?? null,
                'function' => $trace['function'] ?? null,
                'class' => $trace['class'] ?? null,
                'type' => $trace['type'] ?? null,
            ];

            // A runaway recursion dies hundreds of frames deep; past this
            // point the frames say nothing the first two hundred did not.
            if (count($frames) >= 200) {
                break;
            }
        }

        // Files repeat across frames constantly, so each is read once.
        $fileCache = [];
        $framesWithCode = 0;

        foreach ($frames as $index => $frame) {
            $frames[$index]['code'] = [];

            if ($framesWithCode >= $maxCodeFrames || ! $frame['file'] || ! $frame['line']) {
                continue;
            }

            if (! array_key_exists($frame['file'], $fileCache)) {
                $fileCache[$frame['file']] = @file($frame['file']);
            }

            $lines = $fileCache[$frame['file']];

            if ($lines === false) {
                continue;
            }

            $code = [];

            for ($i = -1 * abs($lineCount); $i <= abs($lineCount); $i++) {
                $code[] = $this->getLineInfo($lines, $frame['line'], $i);
            }

            // Reindexed, or the filtered gaps make json_encode emit an
            // object where the server expects a list.
            $frames[$index]['code'] = array_values(array_filter($code));

            if (count($frames[$index]['code'])) {
                $framesWithCode++;
            }
        }

        return $frames;
    }

    private function getLineInfo(array $lines, int $line, int $i): ?array
    {
        $currentLine = $line + $i;

        $index = $currentLine - 1;

        if (! array_key_exists($index, $lines)) {
            return null;
        }

        return [
            'line_number' => $currentLine,
            'line' => $lines[$index],
        ];
    }

    public function isSkipException(mixed $exceptionClass): bool
    {
        return in_array($exceptionClass, config('larabug.except'));
    }

    /**
     * Never throws: it runs inside the capture, where an exception of its own
     * would take the report with it. It used to read the application's cache,
     * which could be down. It is memory now, and data without the expected
     * keys only makes a key of empty parts.
     */
    public function isSleepingException(array $data): bool
    {
        try {
            return $this->isSleeping($this->createExceptionString($data));
        } catch (Throwable) {
            return false;
        }
    }

    private function isSleeping(string $key): bool
    {
        if ($this->sleepSeconds() <= 0) {
            return false;
        }

        return (self::$sleepingUntil[$key] ?? 0) > Carbon::now()->getTimestamp();
    }

    private function sleepSeconds(): int
    {
        return (int) config('larabug.sleep', 0);
    }

    private function createExceptionString(array $data): string
    {
        $parts = array_map(
            fn (string $part) => is_scalar($data[$part] ?? null) ? (string) $data[$part] : '',
            ['host', 'method', 'exception', 'line', 'file', 'class']
        );

        $string = implode('_', $parts);

        // Hashed so the key never exceeds cache key length limits (255 chars for the database driver).
        return 'larabug.'.md5($string);
    }

    /**
     * @param  array<string, mixed>  $exception
     * @param  string  $occurredAt  ISO 8601 in UTC. A server that predates the
     *                              field ignores it and uses the arrival time.
     */
    private function logError(array $exception, string $occurredAt): ?ResponseInterface
    {
        // The issue limit is reached for the moment, or the account is being
        // rate limited. Sending would collect another refusal and cost the
        // application a round trip per exception, which is the worst moment to
        // be slow. Resumes on its own: a rate limit within the minute.
        if (! LimitBackoff::allows(LimitBackoff::ISSUES)) {
            return null;
        }

        $response = $this->client->report([
            'exception' => $exception,
            'user' => $this->getUser(),
            'occurred_at' => $occurredAt,
        ]);

        LimitBackoff::record($response, LimitBackoff::ISSUES);

        return $response;
    }

    /**
     * The user the exception happened to, when there is one.
     *
     * Resolving the user can run a query of its own (a session, a "remember
     * me" cookie, a token), against the database that may well be the reason
     * there is an exception at all. A user that cannot be resolved is left
     * out; the report still goes.
     *
     * @return array<string, mixed>|null
     */
    public function getUser(): ?array
    {
        if (! function_exists('auth')) {
            return null;
        }

        if (! (app() instanceof Application)) {
            return null;
        }

        try {
            $user = auth()->user();

            if ($user instanceof Larabugable) {
                return $user->toLarabug();
            }

            if ($user instanceof Model) {
                return $user->toArray();
            }
        } catch (Throwable) {
            // Not worth the report it would cost.
        }

        return null;
    }

    /**
     * Remember for this process that the exception was just reported, so a
     * repeat within `sleep` seconds is counted rather than sent. Kept in
     * memory, never in the application's cache: across processes, the server
     * groups repeats. Capped, so a long lived worker that sees endless
     * distinct exceptions forgets the oldest rather than growing.
     */
    public function addExceptionToSleep(array $data): bool
    {
        try {
            return $this->sleep($this->createExceptionString($data));
        } catch (Throwable) {
            return false;
        }
    }

    private function sleep(string $key): bool
    {
        $seconds = $this->sleepSeconds();

        if ($seconds <= 0) {
            return false;
        }

        unset(self::$sleepingUntil[$key]);

        self::$sleepingUntil[$key] = Carbon::now()->getTimestamp() + $seconds;

        if (count(self::$sleepingUntil) > self::$maxSleeping) {
            array_shift(self::$sleepingUntil);
        }

        return true;
    }

    /**
     * Count a repeat held back by the sleep window. The first one held back is
     * kept whole, so the count can be sent on its own at the end of the
     * process when the exception does not come round again. Only for so many
     * exceptions at a time: a report is the size of its stack trace, and past
     * that the count waits for the next report of the exception instead.
     *
     * @param  array<string, mixed>  $data
     */
    private function holdBack(string $key, array $data, string $occurredAt, ?float $sampleRate): void
    {
        $held = self::$heldBack[$key] ?? ['count' => 0, 'report' => null];

        $held['count']++;

        $keptWhole = count(array_filter(self::$heldBack, fn (array $entry) => $entry['report'] !== null));

        if ($held['report'] === null && $keptWhole < self::$maxHeldBackReports) {
            $held['report'] = [
                'exception' => $data,
                'user' => $this->getUser(),
                'occurred_at' => $occurredAt,
                'sample_rate' => $sampleRate,
            ];
        }

        unset(self::$heldBack[$key]);

        self::$heldBack[$key] = $held;

        if (! self::$flushesOnShutdown) {
            self::$flushesOnShutdown = true;

            register_shutdown_function(fn () => $this->flushHeldBackRepeats());
        }

        if (count(self::$heldBack) > self::$maxSleeping) {
            array_shift(self::$heldBack);
        }
    }

    /**
     * How many repeats of the exception were held back, now that a report of
     * it is going out and carries them.
     */
    private function takeHeldBack(string $key): int
    {
        $count = self::$heldBack[$key]['count'] ?? 0;

        unset(self::$heldBack[$key]);

        return $count;
    }

    /**
     * Send the repeats held back by the sleep window, each exception as one
     * report whose `repeats` is how many occurrences it stands for. With
     * $onlyOnesPastTheirWindow, a process that outlives the request (Octane,
     * a queue worker) keeps rolling up those still inside it. Never throws.
     */
    public function flushHeldBackRepeats(bool $onlyOnesPastTheirWindow = false): void
    {
        if (self::$heldBack === [] || self::$capturing) {
            return;
        }

        self::$capturing = true;

        try {
            $now = Carbon::now()->getTimestamp();

            foreach (self::$heldBack as $key => $held) {
                if ($onlyOnesPastTheirWindow && (self::$sleepingUntil[$key] ?? 0) > $now) {
                    continue;
                }

                unset(self::$heldBack[$key]);

                if ($held['report'] === null) {
                    continue;
                }

                $exception = [...$held['report']['exception'], 'repeats' => $held['count']];

                if ($held['report']['sample_rate'] !== null) {
                    $exception['sample_rate'] = $held['report']['sample_rate'];
                }

                if (! LimitBackoff::allows(LimitBackoff::ISSUES)) {
                    continue;
                }

                $response = $this->client->report([
                    'exception' => $exception,
                    'user' => $held['report']['user'],
                    'occurred_at' => $held['report']['occurred_at'],
                ]);

                LimitBackoff::record($response, LimitBackoff::ISSUES);
            }
        } catch (Throwable) {
            //
        } finally {
            self::$capturing = false;
        }
    }

    public static function hasHeldBackRepeats(): bool
    {
        return self::$heldBack !== [];
    }

    /**
     * The exception handler's way in, where handle() is the application's
     * own. Only this one is sampled: an exception the application hands to
     * LaraBug itself is always sent.
     *
     * @internal Called by the reportable callback the service provider registers.
     */
    public function handleReported(Throwable $exception): mixed
    {
        $rate = $this->configuredSampleRate();

        if ($rate <= 0.0) {
            return false;
        }

        if ($rate < 1.0 && mt_rand() / mt_getrandmax() >= $rate) {
            return false;
        }

        self::$sampled = true;

        try {
            return $this->handle($exception);
        } finally {
            self::$sampled = false;
        }
    }

    /**
     * The rate this capture was sampled at, null when it was not sampled: an
     * explicit report, or a rate of 1, which the server takes as the default.
     */
    private function sampleRateOfThisCapture(): ?float
    {
        if (! self::$sampled) {
            return null;
        }

        $rate = $this->configuredSampleRate();

        return $rate < 1.0 ? $rate : null;
    }

    private function configuredSampleRate(): float
    {
        return max(0.0, min(1.0, (float) config('larabug.exceptions.sample_rate', 1.0)));
    }

    /**
     * @internal For tests, which share one process and its static state.
     */
    public static function forgetSleepingExceptions(): void
    {
        self::$sleepingUntil = [];
        self::$heldBack = [];
        self::$sampled = false;
    }
}
