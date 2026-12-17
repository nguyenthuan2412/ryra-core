<?php

namespace Ryra\Core\Messenger\Transport\Database;

use Ryra\Core\Contracts\Database\ConnectionManager;
use Ryra\Core\Database\Connection;
use Ryra\Core\Messenger\Envelope;
use Ryra\Core\Messenger\Serialization\SerializerInterface;
use Ryra\Core\Messenger\Stamp\DelayStamp;
use Ryra\Core\Messenger\Stamp\NonSendableStampInterface;
use Ryra\Core\Messenger\Stamp\TransportMessageIdStamp;
use Ryra\Core\Messenger\Transport\SenderInterface;

class DatabaseSender implements SenderInterface
{
    public function __construct(
        private ConnectionManager $connectionManager,
        private SerializerInterface $serializer,
        private string $queue = 'default',
    ) {}

    public function send(Envelope $envelope): Envelope
    {
        /** @var Connection $connection */
        $connection = $this->connectionManager->getConnection();
        JobTables::ensure($connection);

        $stamps = $envelope->withoutStampsOfType(NonSendableStampInterface::class);
        $delayStamp = $envelope->getStamp(DelayStamp::class);
        $delaySeconds = $delayStamp !== null ? max(0, $delayStamp->getDelay()) : 0;
        $now = \time();

        $id = $connection->table(JobTables::JOBS)->insertGetId([
            'queue' => $this->queue,
            'body' => JobTables::encode($this->serializer->encode($envelope->getBody())),
            'headers' => !empty($stamps) ? JobTables::encode($this->serializer->encode($stamps)) : null,
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $now + $delaySeconds,
            'created_at' => $now,
        ]);

        return $envelope->addStamp(new TransportMessageIdStamp($id));
    }
}
