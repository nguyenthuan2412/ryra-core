<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc;

use JsonException;
use Ryra\Core\JsonRpc\Exception\InternalErrorException;
use Ryra\Core\JsonRpc\Exception\InvalidRequestException;
use Ryra\Core\JsonRpc\Exception\ParseErrorException;
use Ryra\Core\JsonRpc\Message\ErrorObject;
use Ryra\Core\JsonRpc\Message\Notification;
use Ryra\Core\JsonRpc\Message\Request;
use Ryra\Core\JsonRpc\Message\Response;
use Ryra\Core\Support\Arrayable;
use stdClass;

class JsonRpcCodec
{
    public function parse(string $payload): mixed
    {
        try {
            return \json_decode($payload, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ParseErrorException($e->getMessage(), $e);
        }
    }

    public function encode(Request|Notification|Response $message): string
    {
        return $this->encodeData($message->toArray());
    }

    /**
     * @param array<int, Request|Notification|Response> $messages
     */
    public function encodeBatch(array $messages): string
    {
        $data = [];

        foreach ($messages as $message) {
            if (!$message instanceof Request && !$message instanceof Notification && !$message instanceof Response) {
                throw new \InvalidArgumentException('Batch items must be Request, Notification, or Response objects.');
            }

            $data[] = $message->toArray();
        }

        return $this->encodeData($data);
    }

    public function decodeMessage(mixed $data): Request|Notification
    {
        $vars = self::objectVars($data);
        if ($vars === null) {
            throw new InvalidRequestException('Invalid Request: message must be a JSON object.');
        }

        if (($vars['jsonrpc'] ?? null) !== JsonRpc::VERSION) {
            throw new InvalidRequestException('Invalid Request: "jsonrpc" must be "2.0".');
        }

        if (!\array_key_exists('method', $vars) || !\is_string($vars['method']) || $vars['method'] === '') {
            throw new InvalidRequestException('Invalid Request: "method" must be a non-empty string.');
        }

        $params = [];
        if (\array_key_exists('params', $vars)) {
            if (!\is_array($vars['params']) && !$vars['params'] instanceof stdClass) {
                throw new InvalidRequestException('Invalid Request: "params" must be an array or object.');
            }

            $normalized = $this->normalizeValue($vars['params']);
            $params = \is_array($normalized) ? $normalized : [];
        }

        if (!\array_key_exists('id', $vars)) {
            return new Notification($vars['method'], $params);
        }

        $id = $vars['id'];
        if ($id !== null && !\is_int($id) && !\is_float($id) && !\is_string($id)) {
            throw new InvalidRequestException('Invalid Request: "id" must be a string, number, or null.');
        }

        return new Request($vars['method'], $params, $id);
    }

    public function decodeResponse(mixed $data): Response
    {
        $vars = self::objectVars($data);
        if ($vars === null) {
            throw new InvalidRequestException('Invalid Response: message must be a JSON object.');
        }

        if (($vars['jsonrpc'] ?? null) !== JsonRpc::VERSION) {
            throw new InvalidRequestException('Invalid Response: "jsonrpc" must be "2.0".');
        }

        if (!\array_key_exists('id', $vars)) {
            throw new InvalidRequestException('Invalid Response: missing "id".');
        }

        $id = $vars['id'];
        if ($id !== null && !\is_int($id) && !\is_float($id) && !\is_string($id)) {
            throw new InvalidRequestException('Invalid Response: "id" must be a string, number, or null.');
        }

        $hasResult = \array_key_exists('result', $vars);
        $hasError = \array_key_exists('error', $vars);
        if ($hasResult === $hasError) {
            throw new InvalidRequestException('Invalid Response: must contain either "result" or "error".');
        }

        if ($hasError) {
            if (self::objectVars($vars['error']) === null) {
                throw new InvalidRequestException('Invalid Response: "error" must be an object.');
            }

            $normalizedError = $this->normalizeValue($vars['error']);
            if (!\is_array($normalizedError)) {
                throw new InvalidRequestException('Invalid Response: "error" must be an object.');
            }

            return Response::error($id, ErrorObject::fromArray($normalizedError));
        }

        return Response::success($id, $this->normalizeValue($vars['result']));
    }

    public function decodeAny(mixed $data): Request|Notification|Response
    {
        $vars = self::objectVars($data);
        if ($vars === null) {
            throw new InvalidRequestException('Invalid message: expected a JSON object.');
        }

        return \array_key_exists('method', $vars)
            ? $this->decodeMessage($data)
            : $this->decodeResponse($data);
    }

    public function normalizeValue(mixed $value): mixed
    {
        if ($value instanceof Arrayable) {
            return $this->normalizeValue($value->toArray());
        }

        if ($value instanceof stdClass) {
            $result = [];
            foreach (\get_object_vars($value) as $key => $item) {
                $result[$key] = $this->normalizeValue($item);
            }

            return $result;
        }

        if (\is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = $this->normalizeValue($item);
            }

            return $result;
        }

        return $value;
    }

    public static function extractId(mixed $data): int|float|string|null
    {
        $vars = self::objectVars($data);
        if ($vars === null || !\array_key_exists('id', $vars)) {
            return null;
        }

        $id = $vars['id'];

        return ($id === null || \is_int($id) || \is_float($id) || \is_string($id)) ? $id : null;
    }

    private function encodeData(mixed $data): string
    {
        try {
            return \json_encode(
                $this->normalizeValue($data),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $e) {
            throw new InternalErrorException('Failed to encode JSON-RPC message: ' . $e->getMessage(), $e);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function objectVars(mixed $data): ?array
    {
        if ($data instanceof stdClass) {
            return \get_object_vars($data);
        }

        if (\is_array($data) && $data !== [] && !\array_is_list($data)) {
            return $data;
        }

        return null;
    }
}
