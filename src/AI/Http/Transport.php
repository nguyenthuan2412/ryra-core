<?php

namespace Ryra\Core\AI\Http;

use Generator;
use Ryra\Core\AI\Exceptions\ProviderException;
use Ryra\Core\App;
use Ryra\Core\Contracts\HttpClient\Http;
use Ryra\Core\HttpClient\Http as HttpClient;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Throwable;

/**
 * The HTTP transport layer is common to all AI drivers.
 *
 * Wrap around core/HttpClient to unify error handling, retry and SSE reading,
 * Avoid each driver repeating these segments.
 */
class Transport
{
    /**
     * Keep up to 8KB of the first part of the body when streaming to display error messages,
     * Do not collect the entire stream into memory.
     */
    protected const ERROR_BODY_LIMIT = 8192;

    public function __construct(
        protected string $provider,
        protected float $timeout = 120,
        protected float $connectTimeout = 10,
        protected int $maxRetries = 2,
        protected int $retryDelayMs = 500,
        /** The bridging queue capacity between the socket reading coroutine and the caller. */
        protected int $channelSize = 64,
        /**
         * HTTP client constructor. Default taken from container; Allow input
         * To test, there is no need to build the entire application.
         *
         * @var (callable():Http)|null
         */
        protected mixed $clientFactory = null,
    ) {}

    /**
     * @param  array<string, string> $headers
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function post(string $url, array $headers, array $body): array
    {
        return $this->request('POST', $url, $headers, $body);
    }

    /**
     * @param  array<string, string> $headers
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function put(string $url, array $headers, array $body): array
    {
        return $this->request('PUT', $url, $headers, $body);
    }

    /**
     * @param  array<string, string> $headers
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function delete(string $url, array $headers, array $body = []): array
    {
        return $this->request('DELETE', $url, $headers, $body);
    }

    /**
     * @param  array<string, string> $headers
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function get(string $url, array $headers): array
    {
        return $this->request('GET', $url, $headers, []);
    }

    /**
     * @param  array<string, string> $headers
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function request(string $method, string $url, array $headers, array $body = []): array
    {
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                return $this->send($method, $url, $headers, $body);
            } catch (ProviderException $e) {
                if (!$e->isRetryable() || $attempt > $this->maxRetries) {
                    throw $e;
                }

                // The supplier clearly states how long you have to wait before obeying and backing off
                // mine is just the floor level.
                $this->sleep(max($this->backoff($attempt), $e->retryAfter() ?? 0));
            }
        }
    }

    /**
     * @param  array<string, string> $headers
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    protected function send(string $method, string $url, array $headers, array $body): array
    {
        // Self-managing the retry loop should turn off HttpClient's retry to avoid duplication.
        $client = $this->client($headers)->timeout($this->timeout)->retry(1);

        $response = match (strtoupper($method)) {
            'GET' => $client->get($url, $body),
            'PUT' => $client->put($url, $body),
            'PATCH' => $client->patch($url, $body),
            'DELETE' => $client->delete($url, $body),
            default => $client->post($url, $body),
        };

        $decoded = $this->decode($response->body());

        if ($response->failed()) {
            throw ProviderException::fromResponse($this->provider, $response->status(), $decoded, $response->body());
        }

        return $decoded;
    }

    /**
     * Open the stream connection and release each SSE event as soon as it is received.
     *
     * HttpClient pushes data through callback so it cannot yield directly from there.
     * In coroutine, we run the request in a separate coroutine and bridge it across the Channel,
     * Thanks to that, the caller receives the token in real time instead of waiting for the end of the response.
     *
     * Interrupt midway: the caller just needs to stop reading (break from the loop / quit the generator). The finally block stops
     * and close the Channel; The other coroutine stops pushing and CLOSES the HTTP CONNECTION - the provider stops generating tokens
     * (no further billing), no coroutine hangs waiting for Channel to fill up.
     *
     * @param  array<string, string> $headers
     * @param  array<string, mixed>  $body
     * @return Generator<int, SseEvent>
     */
    public function stream(string $url, array $headers, array $body): Generator
    {
        if (!$this->inCoroutine()) {
            yield from $this->streamBuffered($url, $headers, $body);
            return;
        }

        $channel = new Channel($this->channelSize);
        $stopped = false;

        Coroutine::create(function () use ($channel, $url, $headers, $body, &$stopped): void {
            try {
                $this->pump($url, $headers, $body, static function (SseEvent $event) use ($channel, &$stopped): bool {
                    // Consumer has stopped reading (Channel closed -> push returns false): indicates pump closes connection.
                    if ($stopped || !$channel->push($event)) {
                        $stopped = true;

                        return false;
                    }

                    return true;
                });
            } catch (Throwable $e) {
                if (!$stopped) {
                    $channel->push($e);
                }
            } finally {
                // Terminator: informs the consumer that the producer has ended.
                if (!$stopped) {
                    $channel->push(null);
                }
            }
        });

        try {
            while (true) {
                $item = $channel->pop();

                if ($item === null || $item === false) {
                    break;
                }

                if ($item instanceof Throwable) {
                    throw $item;
                }

                yield $item;
            }
        } finally {
            // Runs even when the consumer abandons the generator: stop the producer + release the Channel.
            $stopped = true;
            $channel->close();
        }
    }

    /**
     * Run request stream and call $onEvent for each SSE event received.
     *
     * @param array<string, string>   $headers
     * @param array<string, mixed>    $body
     * @param callable(SseEvent):(bool|void) $onEvent return false to stop (close the connection).
     */
    protected function pump(string $url, array $headers, array $body, callable $onEvent): void
    {
        $parser = new SseParser();
        $errorBody = '';
        $stopped = false;

        // When reading in chunks, Swoole returns raw bytes and does not decompress itself.
        // Ask the server to send the original so that SSE parsing and error messages are not broken.
        $headers['Accept-Encoding'] = 'identity';

        $response = $this->client($headers)->stream(
            $url,
            static function (string $chunk) use ($parser, $onEvent, &$errorBody, &$stopped): bool {
                if ($stopped) {
                    return false;
                }
                if (strlen($errorBody) < static::ERROR_BODY_LIMIT) {
                    $errorBody .= $chunk;
                }

                foreach ($parser->push($chunk) as $event) {
                    if ($onEvent($event) === false) {
                        $stopped = true;

                        return false; // HttpClient closes the connection
                    }
                }

                return true;
            },
            $body,
        );

        if ($stopped) {
            return; // caller actively stops: not an error
        }

        if ($response->failed()) {
            throw ProviderException::fromResponse(
                $this->provider,
                $response->status(),
                $this->decode($errorBody),
                $errorBody,
            );
        }

        if (($tail = $parser->flush()) !== null) {
            $onEvent($tail);
        }
    }

    /**
     * Fallback when running outside coroutine (CLI, unit test): collect everything and release it at once.
     *
     * @param  array<string, string> $headers
     * @param  array<string, mixed>  $body
     * @return Generator<int, SseEvent>
     */
    protected function streamBuffered(string $url, array $headers, array $body): Generator
    {
        $events = [];

        $this->pump($url, $headers, $body, static function (SseEvent $event) use (&$events): void {
            $events[] = $event;
        });

        yield from $events;
    }

    /**
     * @param array<string, string> $headers
     */
    protected function client(array $headers): Http
    {
        return $this->resolveClient()
            ->asJson()
            ->acceptJson()
            ->withHeaders($headers)
            ->connectTimeout($this->connectTimeout);
    }

    /**
     * Prioritize pulling from the container to respect the application's configuration; if container
     * If not started (CLI script, test), then automatically build the default client.
     */
    protected function resolveClient(): Http
    {
        if ($this->clientFactory !== null) {
            return ($this->clientFactory)();
        }

        try {
            return App::service('http.client');
        } catch (Throwable) {
            return new HttpClient();
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function decode(string $raw): array
    {
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Backoff is exponential in number of attempts, in seconds.
     */
    protected function backoff(int $attempt): float
    {
        return ($this->retryDelayMs * (2 ** ($attempt - 1))) / 1000;
    }

    /**
     * In coroutine, you must use Coroutine::sleep to not block the worker.
     */
    protected function sleep(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        if ($this->inCoroutine()) {
            Coroutine::sleep($seconds);
            return;
        }

        usleep((int) ($seconds * 1_000_000));
    }

    /**
     * Is running inside Swoole's coroutine or not.
     * Outside the Swoole environment (unit test, CLI script) will return false.
     */
    protected function inCoroutine(): bool
    {
        if (!class_exists(Coroutine::class)) {
            return false;
        }

        try {
            return Coroutine::getCid() > 0;
        } catch (Throwable) {
            return false;
        }
    }
}
