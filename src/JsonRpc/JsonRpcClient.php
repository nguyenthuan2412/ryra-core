<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc;

use Ryra\Core\JsonRpc\Exception\JsonRpcException;
use Ryra\Core\JsonRpc\Message\ErrorObject;
use Ryra\Core\JsonRpc\Message\Notification;
use Ryra\Core\JsonRpc\Message\Request;
use Ryra\Core\JsonRpc\Message\Response;
use Ryra\Core\JsonRpc\Transport\TransportInterface;

class JsonRpcClient
{
    protected ?\Closure $notificationErrorHandler = null;

    protected int $nextId = 1;

    public function __construct(
        protected TransportInterface $transport,
        protected JsonRpcCodec $codec = new JsonRpcCodec(),
        protected MethodRegistry $methods = new MethodRegistry(),
    ) {}

    public function on(string $method, callable $handler): static
    {
        $this->methods->on($method, $handler);

        return $this;
    }

    public function methods(): MethodRegistry
    {
        return $this->methods;
    }

    public function onNotificationError(callable $handler): static
    {
        $this->notificationErrorHandler = $handler(...);

        return $this;
    }

    /**
     * Send a request and wait for the matching response. Incoming requests or notifications
     * from the server are dispatched through the registered handlers while waiting.
     */
    public function request(string $method, array $params = [], ?float $timeout = null): mixed
    {
        $id = $this->nextId++;

        try {
            $this->transport->send($this->codec->encode(new Request($method, $params, $id)));
        } catch (\Throwable $e) {
            throw new JsonRpcException(
                'Failed to send JSON-RPC request: ' . $e->getMessage(),
                ErrorCode::INTERNAL_ERROR,
                null,
                $e,
            );
        }

        while (true) {
            $raw = $this->transport->receive($timeout);
            if ($raw === null) {
                throw new JsonRpcException(
                    'JSON-RPC connection closed or timed out while waiting for response.',
                    ErrorCode::INTERNAL_ERROR,
                );
            }

            $decoded = $this->codec->parse($raw);
            $items = \is_array($decoded) ? $decoded : [$decoded];
            $matched = null;

            foreach ($items as $item) {
                $message = $this->codec->decodeAny($item);

                if ($message instanceof Request) {
                    $this->handleIncomingRequest($message);
                    continue;
                }

                if ($message instanceof Notification) {
                    $this->handleIncomingNotification($message);
                    continue;
                }

                if ($message->id === $id) {
                    $matched = $message;
                }
            }

            if ($matched !== null) {
                if ($matched->error !== null) {
                    throw new JsonRpcException(
                        $matched->error->message,
                        $matched->error->code,
                        $matched->error->hasData ? $matched->error->data : null,
                    );
                }

                return $matched->result;
            }
        }
    }

    public function notify(string $method, array $params = []): void
    {
        try {
            $this->transport->send($this->codec->encode(new Notification($method, $params)));
        } catch (\Throwable $e) {
            throw new JsonRpcException(
                'Failed to send JSON-RPC notification: ' . $e->getMessage(),
                ErrorCode::INTERNAL_ERROR,
                null,
                $e,
            );
        }
    }

    public function close(): void
    {
        $this->transport->close();
    }

    protected function handleIncomingRequest(Request $request): void
    {
        try {
            $result = $this->methods->dispatch($request->method, $request->params, $request);
            $response = Response::success($request->id, $result);
        } catch (JsonRpcException $e) {
            $response = Response::error($request->id, $e->toErrorObject());
        } catch (\Throwable $e) {
            $error = new ErrorObject(
                ErrorCode::INTERNAL_ERROR,
                $e->getMessage() !== '' ? $e->getMessage() : 'Internal error',
            );
            $response = Response::error($request->id, $error);
        }

        $this->transport->send($this->codec->encode($response));
    }

    protected function handleIncomingNotification(Notification $notification): void
    {
        try {
            $this->methods->dispatch($notification->method, $notification->params, $notification);
        } catch (\Throwable $e) {
            if ($this->notificationErrorHandler !== null) {
                ($this->notificationErrorHandler)($notification, $e);
            }
        }
    }
}
