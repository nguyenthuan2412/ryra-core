<?php

namespace Ryra\Core\Messenger\Transport\AMQP;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Connection\AMQPConnectionConfig;
use PhpAmqpLib\Connection\AMQPConnectionFactory;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * RabbitMQ connection (php-amqplib): declare queue / exchange according to config, send messages (including timer) and receive
 * push message (basic_consume + prefetch). If the connection is broken, the next call will automatically reconnect.
 *
 * Timer: exchange type "x-delayed-message" (need rabbitmq_delayed_message_exchange plugin), use header
 * x-delay; The rest use RabbitMQ's built-in "delay queue": messages are in queue "<queue>.delay.<ms>" (TTL = ms),
 * When it expires, the dead-letter will return to the correct destination queue. No plugins needed.
 */
class Connection
{
    private ?AbstractConnection $connection = null;

    private ?AMQPChannel $channel = null;

    /** @var array<string, true> */
    private array $queues = [];

    /** @var array<string, true> */
    private array $exchanges = [];

    public function __construct(private AMQPConfig $config)
    {
    }

    public function config(): AMQPConfig
    {
        return $this->config;
    }

    public function channel(): AMQPChannel
    {
        if ($this->channel !== null && $this->channel->is_open() && $this->connection?->isConnected()) {
            return $this->channel;
        }
        $this->close();
        $this->connection = $this->createConnection();
        $this->channel = $this->connection->channel();
        $this->queues = $this->exchanges = [];

        return $this->channel;
    }

    /** Send message to queue; $delayMs > 0: the message only reaches the worker after that many milliseconds. */
    public function publishMessage(AMQPMessage $message, string $queue = '', int $delayMs = 0): void
    {
        $queue = $queue !== '' ? $queue : $this->config->defaultQueue();
        $channel = $this->channel();
        $this->declareQueue($queue, $channel);
        $message->set('delivery_mode', AMQPMessage::DELIVERY_MODE_PERSISTENT);
        $exchange = (string) ($this->config->getQueueConfig($queue)['exchange'] ?? '');

        if ($delayMs > 0) {
            if ($exchange !== '' && $this->config->getExchangeConfig($exchange)['type'] === 'x-delayed-message') {
                $message->set('application_headers', new AMQPTable(['x-delay' => $delayMs]));
                $channel->basic_publish($message, $exchange, $queue);

                return;
            }
            $channel->basic_publish($message, '', $this->declareDelayQueue($queue, $exchange, $delayMs, $channel));

            return;
        }

        $channel->basic_publish($message, $exchange, $queue);
    }

    /**
     * Receive push messages. $onMessage(AMQPMessage) is called for each message; $onTick() called after each wait (so
     * ack the work is done, check stops). Returns when $shouldStop() = true. Connection error is thrown for the calling party to handle.
     *
     * @param string[] $queues
     */
    public function consume(array $queues, int $prefetch, callable $onMessage, ?callable $onTick = null, ?callable $shouldStop = null, float $tick = 0.5): void
    {
        $channel = $this->channel();
        $channel->basic_qos(0, max(1, $prefetch), false);
        foreach ($queues as $queue) {
            $this->declareQueue($queue, $channel);
            $channel->basic_consume($queue, '', false, false, false, false, $onMessage);
        }

        while ($channel->is_consuming() && !($shouldStop && $shouldStop())) {
            try {
                $channel->wait(null, false, $tick);
            } catch (AMQPTimeoutException) {
                // timeout: no new messages, working periodically below
            }
            if ($onTick) {
                $onTick();
            }
        }
    }

    /** Get ONE message (pull), null if queue is empty. Messages must be ack / nack after processing. */
    public function get(string $queue): ?AMQPMessage
    {
        $channel = $this->channel();
        $this->declareQueue($queue, $channel);

        return $channel->basic_get($queue);
    }

    public function close(): void
    {
        try {
            $this->channel?->close();
        } catch (\Throwable) {
        }
        try {
            $this->connection?->close();
        } catch (\Throwable) {
        }
        $this->channel = null;
        $this->connection = null;
    }

    private function createConnection(): AbstractConnection
    {
        $t = $this->config->timeouts();
        $last = null;
        foreach ($this->config->getHosts() as $host) {
            $cfg = new AMQPConnectionConfig();
            $cfg->setHost($host['host']);
            $cfg->setPort($host['port']);
            $cfg->setUser($host['user']);
            $cfg->setPassword($host['password']);
            $cfg->setVhost($host['vhost']);
            $cfg->setConnectionTimeout($t['connection']);
            $cfg->setReadTimeout($t['read_write']);
            $cfg->setWriteTimeout($t['read_write']);
            $cfg->setHeartbeat($t['heartbeat']);
            try {
                return AMQPConnectionFactory::create($cfg);
            } catch (\Throwable $e) {
                $last = $e;
            }
        }

        throw $last ?? new \RuntimeException('The AMQP server is not configured.');
    }

    private function declareQueue(string $name, AMQPChannel $channel): void
    {
        if (isset($this->queues[$name])) {
            return;
        }
        $cfg = $this->config->getQueueConfig($name);
        $channel->queue_declare($name, false, $cfg['durable'], $cfg['exclusive'], $cfg['auto_delete'], false, $cfg['arguments']);
        if (!empty($cfg['exchange'])) {
            $this->declareExchange($cfg['exchange'], $channel);
            $channel->queue_bind($name, $cfg['exchange'], $name);
        }
        $this->queues[$name] = true;
    }

    private function declareExchange(string $name, AMQPChannel $channel): void
    {
        if (isset($this->exchanges[$name])) {
            return;
        }
        $cfg = $this->config->getExchangeConfig($name);
        $channel->exchange_declare($name, $cfg['type'], false, $cfg['durable'], $cfg['auto_delete'], false, false, $cfg['arguments']);
        $this->exchanges[$name] = true;
    }

    /** Queue waits for a delay: when the TTL expires, the message returns to the destination queue (via its exchange). Automatically deletes when not in use. */
    private function declareDelayQueue(string $queue, string $exchange, int $delayMs, AMQPChannel $channel): string
    {
        $name = "{$queue}.delay.{$delayMs}";
        if (!isset($this->queues[$name])) {
            $channel->queue_declare($name, false, true, false, false, false, new AMQPTable([
                'x-message-ttl' => $delayMs,
                'x-dead-letter-exchange' => $exchange,
                'x-dead-letter-routing-key' => $queue,
                'x-expires' => $delayMs + 60000,
            ]));
            $this->queues[$name] = true;
        }

        return $name;
    }
}
