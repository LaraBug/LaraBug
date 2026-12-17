<?php

namespace LaraBug;

use Throwable;
use LaraBug\Http\Client;
use Illuminate\Support\Carbon;
use LaraBug\Filters\DataFilter;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Session;

class LaraBug
{
    /** @var Client */
    private $client;

    /** @var DataFilter */
    private $dataFilter;

    /** @var null|string */
    private $lastExceptionId;

    /** @var array */
    private static $customContext = [];

    /**
     * When each recently reported exception may be sent again, by its key.
     * Kept in memory for the life of the process rather than in the
     * application's cache, and capped so a long running worker cannot grow it
     * without end.
     *
     * @var array<string, int>
     */
    private static $sleeping = [];

    /** @var int */
    private static $maxSleeping = 1000;

    /**
     * Re-entry guard. Set while handle() is executing so any exception
     * thrown *inside* the capture path (HTTP errors, serialization, etc.)
     * can't recursively trigger another capture and blow the stack.
     *
     * @var bool
     */
    private static $capturing = false;

    /**
     * @param Client $client
     */
    public function __construct(Client $client)
    {
        $this->client = $client;
        $this->dataFilter = new DataFilter(config('larabug.blacklist', []));
    }

    /**
     * Set custom context data that will be sent with the next exception
     * 
     * @param array $context
     * @return void
     */
    public static function context(array $context)
    {
        self::$customContext = array_merge(self::$customContext, $context);
    }

    /**
     * Clear custom context data
     * 
     * @return void
     */
    public static function clearContext()
    {
        self::$customContext = [];
    }

    /**
     * @param Throwable $exception
     * @param string $fileType
     * @return bool|mixed
     */
    public function handle(Throwable $exception, $fileType = 'php', array $customData = [])
    {
        // Drop any capture that re-enters while another capture is still in flight.
        // Without this, an error thrown inside logError() would be caught by
        // Laravel's handler and fed back into handle(), looping forever.
        if (self::$capturing) {
            return false;
        }

        self::$capturing = true;

        try {
            if ($this->isSkipEnvironment()) {
                return false;
            }

            $data = $this->getExceptionData($exception);

            if ($this->isSkipException($data['class'])) {
                return false;
            }

            if ($this->isSleepingException($data)) {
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

                // A JavaScript error's file is a URL in the browser, never a path on
                // this server, so there is no source to read here. Reading it handed
                // any anonymous caller an arbitrary file read, and the browser stack
                // in $data['exception'] is the context that belongs in the report.
                $data['executor'] = [];
            }

            $rawResponse = $this->logError($data);

            if (!$rawResponse) {
                return false;
            }

            $response = json_decode($rawResponse->getBody()->getContents());

            if (isset($response->id)) {
                $this->setLastExceptionId($response->id);
            }

            if (config('larabug.sleep') !== 0) {
                $this->addExceptionToSleep($data);
            }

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

    /**
     * @return bool
     */
    public function isSkipEnvironment()
    {
        if (count(config('larabug.environments', [])) == 0) {
            return true;
        }

        if (in_array(App::environment(), config('larabug.environments', []))) {
            return false;
        }

        return true;
    }

    /**
     * @param string|null $id
     */
    private function setLastExceptionId(?string $id)
    {
        $this->lastExceptionId = $id;
    }

    /**
     * Get the last exception id given to us by the larabug API.
     * @return string|null
     */
    public function getLastExceptionId()
    {
        return $this->lastExceptionId;
    }

    /**
     * @param Throwable $exception
     * @return array
     */
    public function getExceptionData(Throwable $exception)
    {
        $data = [];

        $data['environment'] = App::environment();
        $data['host'] = Request::server('SERVER_NAME');
        $data['method'] = Request::method();
        $data['fullUrl'] = Request::fullUrl();
        $data['exception'] = $exception->getMessage() ?? '-';
        $data['error'] = $exception->getTraceAsString();
        $data['line'] = $exception->getLine();
        $data['file'] = $exception->getFile();
        $data['class'] = get_class($exception);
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
            'COOKIE' => $this->filterVariables(Request::cookie()),
            'SESSION' => $this->filterVariables(Request::hasSession() ? Session::all() : []),
            'HEADERS' => $this->filterVariables(Request::header()),
            'PARAMETERS' => $this->filterVariables($this->filterParameterValues(Request::all()))
        ];

        $data['storage'] = array_filter($data['storage']);

        $count = config('larabug.lines_count');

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

        // Get project version
        $data['project_version'] = config('larabug.project_version', null);

        // Add custom context data
        if (!empty(self::$customContext)) {
            $data['custom_data'] = self::$customContext;
            // Clear context after adding to exception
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
     * @param array $parameters
     * @return array
     */
    public function filterParameterValues($parameters)
    {
        return $this->dataFilter->filterParameterValues($parameters);
    }

    /**
     * Determines whether the given parameter value should be filtered.
     *
     * @param mixed $value
     * @return bool
     */
    public function shouldParameterValueBeFiltered($value)
    {
        return $this->dataFilter->shouldParameterValueBeFiltered($value);
    }

    /**
     * @param $variables
     * @return array
     */
    public function filterVariables($variables)
    {
        return $this->dataFilter->filterVariables($variables);
    }

    /**
     * Gets information from the line.
     *
     * @param $lines
     * @param $line
     * @param $i
     *
     * @return array|void
     */
    private function getLineInfo($lines, $line, $i)
    {
        $currentLine = $line + $i;

        $index = $currentLine - 1;

        if (!array_key_exists($index, $lines)) {
            return;
        }

        return [
            'line_number' => $currentLine,
            'line' => $lines[$index],
        ];
    }

    /**
     * @param $exceptionClass
     * @return bool
     */
    public function isSkipException($exceptionClass)
    {
        return in_array($exceptionClass, config('larabug.except'));
    }

    /**
     * @param array $data
     * @return bool
     */
    public function isSleepingException(array $data)
    {
        if (config('larabug.sleep', 0) == 0) {
            return false;
        }

        $until = self::$sleeping[$this->createExceptionString($data)] ?? 0;

        return Carbon::now()->getTimestamp() < $until;
    }

    /**
     * @param array $data
     * @return string
     */
    private function createExceptionString(array $data)
    {
        $string = $data['host'] . '_' . $data['method'] . '_' . $data['exception'] . '_' . $data['line'] . '_' . $data['file'] . '_' . $data['class'];
        
        // Hashed so the key stays short however long the message is.
        return 'larabug.' . md5($string);
    }

    /**
     * @param $exception
     * @return \GuzzleHttp\Promise\PromiseInterface|\Psr\Http\Message\ResponseInterface|null
     */
    private function logError($exception)
    {
        return $this->client->report([
            'exception' => $exception,
            'user' => $this->getUser(),
        ]);
    }

    /**
     * @return array|null
     */
    public function getUser()
    {
        if (function_exists('auth') && (app() instanceof \Illuminate\Foundation\Application && auth()->check())) {
            /** @var \Illuminate\Contracts\Auth\Authenticatable $user */
            $user = auth()->user();

            if ($user instanceof \LaraBug\Concerns\Larabugable) {
                return $user->toLarabug();
            }

            if ($user instanceof \Illuminate\Database\Eloquent\Model) {
                return $user->toArray();
            }
        }

        return null;
    }

    /**
     * @param array $data
     * @return bool
     */
    public function addExceptionToSleep(array $data)
    {
        $now = Carbon::now()->getTimestamp();

        self::$sleeping = array_filter(self::$sleeping, function ($until) use ($now) {
            return $until > $now;
        });

        $key = $this->createExceptionString($data);

        // Re-added at the end, so when the cap is reached the oldest go first.
        unset(self::$sleeping[$key]);
        self::$sleeping[$key] = $now + (int) config('larabug.sleep');

        if (count(self::$sleeping) > self::$maxSleeping) {
            self::$sleeping = array_slice(self::$sleeping, -self::$maxSleeping, null, true);
        }

        return true;
    }
}
