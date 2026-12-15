<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc;

use Ryra\Core\JsonRpc\Exception\InternalErrorException;
use Ryra\Core\JsonRpc\Exception\InvalidRequestException;
use Ryra\Core\JsonRpc\Exception\JsonRpcException;
use Ryra\Core\JsonRpc\Exception\ParseErrorException;
use Ryra\Core\JsonRpc\Message\Notification;
use Ryra\Core\JsonRpc\Message\Request;
use Ryra\Core\JsonRpc\Message\Response;
use Ryra\Core\JsonRpc\Transport\TransportInterface;

class JsonRpcServer
{
    protected ?\Closure $notificationErrorHandler = null;

    public function __construct(
        protected JsonRpcCodec $codec = new JsonRpcCodec(),
        protected MethodRegistry $methods = new MethodRegistry(),
    ) {}

    public function on(string $method, callable $handler): static
    {
        $this->methods->on($method, $handler);

        return $this;
    }

    /**
     * Register a controller class using #[JsonRpcNamespace]/#[JsonRpcController] and #[JsonRpcMethod].
     */
    public function controller(string $controllerClass): static
    {
        $this->methods->registerController($controllerClass);

        return $this;
    }

    /**
     * @param array<int, class-string> $controllers
     */
    public function controllers(array $controllers): static
    {
        $this->methods->registerControllers($controllers);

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
     * Handle a raw JSON-RPC payload (single message or batch) and return the encoded response,
     * or null when the payload contains only notifications.
     */
    public function handle(string $payload): ?string
    {
        try {
            $decoded = $this->codec->parse($payload);
        } catch (ParseErrorException $e) {
            return $this->codec->encode(Response::error(null, $e->toErrorObject()));
        }

        if (\is_array($decoded)) {
            if ($decoded === []) {
                $error = new InvalidRequestException('Invalid Request: empty batch.');

                return $this->codec->encode(Response::error(null, $error->toErrorObject()));
            }

            $responses = [];
            foreach ($decoded as $item) {
                $response = $this->handleItem($item);
                if ($response !== null) {
                    $responses[] = $response;
                }
            }

            return $responses === [] ? null : $this->codec->encodeBatch($responses);
        }

        $response = $this->handleItem($decoded);

        return $response === null ? null : $this->codec->encode($response);
    }

    public function handleRequest(Request $request): Response
    {
        try {
            $result = $this->methods->dispatch($request->method, $request->params, $request);

            return Response::success($request->id, $result);
        } catch (JsonRpcException $e) {
            return Response::error($request->id, $e->toErrorObject());
        } catch (\Throwable $e) {
            $error = new InternalErrorException($e->getMessage() !== '' ? $e->getMessage() : 'Internal error', $e);

            return Response::error($request->id, $error->toErrorObject());
        }
    }

    public function handleNotification(Notification $notification): void
    {
        try {
            $this->methods->dispatch($notification->method, $notification->params, $notification);
        } catch (\Throwable $e) {
            if ($this->notificationErrorHandler !== null) {
                ($this->notificationErrorHandler)($notification, $e);
            }
        }
    }

    /**
     * Serve requests from a transport until it closes.
     */
    public function serve(TransportInterface $transport, ?float $timeout = null): void
    {
        try {
            while (($payload = $transport->receive($timeout)) !== null) {
                if (\trim($payload) === '') {
                    continue;
                }

                $response = $this->handle($payload);
                if ($response !== null) {
                    $transport->send($response);
                }
            }
        } finally {
            $transport->close();
        }
    }

    protected function handleItem(mixed $item): ?Response
    {
        try {
            $message = $this->codec->decodeMessage($item);
        } catch (JsonRpcException $e) {
            return Response::error(JsonRpcCodec::extractId($item), $e->toErrorObject());
        }

        if ($message instanceof Notification) {
            $this->handleNotification($message);

            return null;
        }

        return $this->handleRequest($message);
    }
}
