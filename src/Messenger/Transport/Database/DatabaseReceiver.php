<?php

namespace Ryra\Core\Messenger\Transport\Database;

use Ryra\Core\Contracts\Database\ConnectionManager;
use Ryra\Core\Database\Connection;
use Ryra\Core\Database\Query\Builder;
use Ryra\Core\Messenger\Envelope;
use Ryra\Core\Messenger\Serialization\SerializerInterface;
use Ryra\Core\Messenger\Stamp\TransportMessageIdStamp;
use Ryra\Core\Messenger\Transport\ReceiverInterface;

/**
 * Pulls jobs from the "jobs" table.
 *
 * A job is claimed by setting reserved_at inside a transaction that locked
 * the row ("for update skip locked" on MySQL 8 / PostgreSQL, so concurrent
 * workers skip each other's rows; SQLite serializes writers), so two workers
 * never receive the same job. A job whose worker died is released again after
 * $retryAfter seconds.
 */
class DatabaseReceiver implements ReceiverInterface
{
    public function __construct(
        private ConnectionManager $connectionManager,
        private SerializerInterface $serializer,
        private int $retryAfter = 90,
    ) {}

    public function get(array $queues = []): ?Envelope
    {
        $connection = $this->connection();

        $row = $connection->transaction(function () use ($connection, $queues): ?array {
            $now = \time();

            $query = $this->jobs()
                ->where('available_at', '<=', $now)
                ->where(function (Builder $query) use ($now): void {
                    $query->whereNull('reserved_at')->orWhere('reserved_at', '<=', $now - $this->retryAfter);
                })
                ->orderBy('id')
                ->lock('for update skip locked');

            if ($queues !== []) {
                $query->whereIn('queue', $queues);
            }

            $row = $query->first();

            if ($row === null) {
                return null;
            }

            $this->jobs()->where('id', $row['id'])->update([
                'reserved_at' => $now,
                'attempts' => (int) $row['attempts'] + 1,
            ]);

            return $row;
        }, 3);

        return $row === null ? null : $this->createEnvelopeFromData($row);
    }

    public function ack(Envelope $envelope): void
    {
        $this->jobs()->where('id', $this->getIdFromEnvelope($envelope))->delete();
    }

    /**
     * Move the job to "failed_jobs" (atomically: both writes or neither).
     */
    public function reject(Envelope $envelope): void
    {
        $id = $this->getIdFromEnvelope($envelope);

        $this->connection()->transaction(function () use ($envelope, $id): void {
            $queue = $this->jobs()->where('id', $id)->value('queue') ?? 'default';

            $this->connection()->table(JobTables::FAILED)->insert([
                'queue' => $queue,
                'body' => JobTables::encode($this->serializer->encode($envelope->getBody())),
                'headers' => JobTables::encode($this->serializer->encode($envelope->getStamps())),
                'failed_at' => \time(),
            ]);

            $this->jobs()->where('id', $id)->delete();
        });
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = $this->connectionManager->getConnection();
        JobTables::ensure($connection);

        return $connection;
    }

    private function jobs(): Builder
    {
        return $this->connection()->table(JobTables::JOBS);
    }

    private function getIdFromEnvelope(Envelope $envelope): mixed
    {
        return $envelope->getStamp(TransportMessageIdStamp::class)->getId();
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createEnvelopeFromData(array $data): Envelope
    {
        $body = $this->serializer->decode(JobTables::decode($data['body']));
        $stamps = !empty($data['headers'])
            ? $this->serializer->decode(JobTables::decode($data['headers']))
            : [];

        $envelope = new Envelope($body, $stamps, sendable: false);

        return $envelope->addStamp(new TransportMessageIdStamp($data['id']));
    }
}
