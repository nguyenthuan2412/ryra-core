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
 * Kết nối RabbitMQ (php-amqplib): khai báo queue / exchange theo config, gửi message (kể cả hẹn giờ) và nhận
 * message dạng đẩy (basic_consume + prefetch). Kết nối hỏng thì lần gọi sau tự kết nối lại.
 *
 * Hẹn giờ: exchange kiểu "x-delayed-message" (cần plugin rabbitmq_delayed_message_exchange) thì dùng header
 * x-delay; còn lại dùng "delay queue" có sẵn của RabbitMQ: message nằm ở queue "<queue>.delay.<ms>" (TTL = ms),
 * hết hạn thì dead-letter về đúng queue đích. Không cần plugin.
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

    /** Gửi message vào queue; $delayMs > 0: message chỉ tới tay worker sau từng ấy mili giây. */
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
     * Nhận message dạng đẩy. $onMessage(AMQPMessage) được gọi cho từng message; $onTick() gọi sau mỗi lần chờ (để
     * ack các việc đã xong, kiểm tra dừng). Trả về khi $shouldStop() = true. Lỗi kết nối ném ra cho bên gọi xử lý.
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
                // hết thời gian chờ: không có message mới, làm việc định kỳ bên dưới
            }
            if ($onTick) {
                $onTick();
            }
        }
    }

    /** Lấy MỘT message (kéo), null nếu queue trống. Message phải được ack / nack sau khi xử lý. */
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

        throw $last ?? new \RuntimeException('Chưa cấu hình máy chủ AMQP.');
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

    /** Queue chờ cho một mức trễ: hết TTL thì message quay về queue đích (qua exchange của nó). Tự xoá khi không dùng. */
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
