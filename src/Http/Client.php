<?php

namespace LaraBug\Http;

use Throwable;
use GuzzleHttp\ClientInterface;
use LaraBug\Cve\LockfileSender;
use LaraBug\Support\SdkVersion;
use LaraBug\Support\LeftoverCleaner;

class Client
{
    /** @var ClientInterface|null */
    protected $client;

    /** @var string */
    protected $login;

    /** @var string */
    protected $project;

    /**
     * @param string $login
     * @param string $project
     * @param ClientInterface|null $client
     */
    public function __construct(string $login, string $project, ?ClientInterface $client = null)
    {
        $this->login = $login;
        $this->project = $project;
        $this->client = $client;
    }

    /**
     * @param array $exception
     * @return \GuzzleHttp\Promise\PromiseInterface|\Psr\Http\Message\ResponseInterface|null
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function report($exception)
    {
        $response = $this->post($exception, []);

        // The server asks for the lockfile on its ingest responses when it has
        // had none from this project for a day. Not on a lockfile's own.
        if ($response !== null && ($exception['type'] ?? null) !== 'cve_scan') {
            try {
                app(LockfileSender::class)->sendIfWanted($response, $this);
            } catch (Throwable $e) {
                // A report must never fail over this.
            }
        }

        return $response;
    }

    /**
     * Report with a short timeout, for what is sent on the side: the lockfile
     * after a composer install or when the server asks for it.
     *
     * @return \Psr\Http\Message\ResponseInterface|null
     */
    public function reportWithin(array $payload, float $seconds)
    {
        return $this->post($payload, [
            'timeout' => $seconds,
            'connect_timeout' => min(2.0, $seconds),
        ]);
    }

    public function hasKeys(): bool
    {
        return $this->login !== '' && $this->project !== '';
    }

    /**
     * @return \Psr\Http\Message\ResponseInterface|null
     */
    protected function post($exception, array $options)
    {
        $response = $this->sendRequest($exception, $options);

        // What an older release still serving during a zero-downtime deploy
        // wrote to the cache after this one cleaned up. Once per process.
        try {
            app(LeftoverCleaner::class)->cleanOncePerProcess();
        } catch (Throwable $e) {
            // Never in the way of a send.
        }

        return $response;
    }

    /**
     * @return \Psr\Http\Message\ResponseInterface|null
     */
    protected function sendRequest($exception, array $options)
    {
        try {
            return $this->getGuzzleHttpClient()->request('POST', config('larabug.server'), $options + [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->login,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                    'User-Agent' => 'LaraBug-Package',
                    'X-LaraBug-Sdk' => SdkVersion::header(),
                ],
                'json' => array_merge([
                    'project' => $this->project,
                    'additional' => [],
                ], $exception),
                'verify' => config('larabug.verify_ssl'),
                'allow_redirects' => [
                    'max' => 5,
                    'strict' => true,  // Preserve POST method on redirects
                    'referer' => true,
                    'protocols' => ['http', 'https'],
                    'track_redirects' => false
                ],
            ]);
        } catch (\GuzzleHttp\Exception\RequestException $e) {
            return $e->getResponse();
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * @return \GuzzleHttp\Client
     */
    public function getGuzzleHttpClient()
    {
        if (! isset($this->client)) {
            $this->client = new \GuzzleHttp\Client([
                'timeout' => 15,
            ]);
        }

        return $this->client;
    }

    /**
     * @param ClientInterface $client
     * @return $this
     */
    public function setGuzzleHttpClient(ClientInterface $client)
    {
        $this->client = $client;

        return $this;
    }
}
