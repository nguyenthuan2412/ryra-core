<?php

namespace Ryra\Core\AI\Tests\Fixtures;

use Generator;
use Ryra\Core\AI\Http\SseEvent;
use Ryra\Core\AI\Http\Transport;

/**
 * Fake Transport: returns the builtin SSE event instead of calling it outside the network.
 */
class FakeTransport extends Transport
{
    /**
     * @var array<int, array{url: string, headers: array, body: array}>
     */
    public array $requests = [];

    /**
     * @param array<int, SseEvent>      $events
     * @param array<string, mixed>|null $response
     */
    public function __construct(
        protected array $events = [],
        protected ?array $response = null,
    ) {
        parent::__construct('fake');
    }

    /**
     * Split the raw SSE string into individual events, simulating the correct data sent by the server.
     *
     * @return array<int, SseEvent>
     */
    public static function eventsFrom(string $raw): array
    {
        $events = [];
        $parser = new \Ryra\Core\AI\Http\SseParser();

        foreach ($parser->push($raw) as $event) {
            $events[] = $event;
        }

        if (($tail = $parser->flush()) !== null) {
            $events[] = $tail;
        }

        return $events;
    }

    public function post(string $url, array $headers, array $body): array
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body];

        return $this->response ?? [];
    }

    public function stream(string $url, array $headers, array $body): Generator
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body];

        yield from $this->events;
    }
}
