<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Controller;

use BackedEnum;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use Ryra\Core\JsonRpc\Exception\InvalidParamsException;
use Ryra\Core\JsonRpc\Message\Notification;
use Ryra\Core\JsonRpc\Message\Request;

class ArgumentBinder
{
    /**
     * Bind JSON-RPC params to the controller method parameters.
     *
     * Supports both named params (JSON object) and positional params (JSON array),
     * as well as type casting and enum conversion.
     *
     * @return array<int, mixed>
     */
    public function bind(ReflectionMethod $method, array $params, Request|Notification|null $message = null): array
    {
        $positional = $params !== [] && \array_is_list($params);
        $arguments = [];

        foreach ($method->getParameters() as $index => $parameter) {
            $name = $parameter->getName();
            $hasValue = $positional
                ? \array_key_exists($index, $params)
                : \array_key_exists($name, $params);

            if ($hasValue) {
                $arguments[] = $this->cast($parameter, $positional ? $params[$index] : $params[$name]);
                continue;
            }

            [$isMessage, $messageValue] = $this->messageArgument($parameter, $message);
            if ($isMessage) {
                $arguments[] = $messageValue;
                continue;
            }

            if ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();
                continue;
            }

            if ($parameter->allowsNull()) {
                $arguments[] = null;
                continue;
            }

            throw new InvalidParamsException(
                "Missing required parameter \"{$name}\".",
                ['parameter' => $name],
            );
        }

        return $arguments;
    }

    /**
     * @return array{0: bool, 1: mixed}
     */
    private function messageArgument(ReflectionParameter $parameter, Request|Notification|null $message): array
    {
        if ($message === null) {
            return [false, null];
        }

        $type = $parameter->getType();
        if ($type === null) {
            return [false, null];
        }

        foreach ($this->namedTypes($type) as $namedType) {
            $name = $namedType->getName();
            if (!$namedType->isBuiltin() && $message instanceof $name) {
                return [true, $message];
            }
        }

        return [false, null];
    }

    private function cast(ReflectionParameter $parameter, mixed $value): mixed
    {
        $type = $parameter->getType();
        if ($type === null) {
            return $value;
        }

        $name = $parameter->getName();

        if ($value === null) {
            if ($type->allowsNull()) {
                return null;
            }

            throw new InvalidParamsException(
                "Invalid parameter \"{$name}\": cannot be null.",
                ['parameter' => $name],
            );
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($this->namedTypes($type) as $candidate) {
                try {
                    return $this->castNamed($candidate, $value, $name);
                } catch (InvalidParamsException) {
                    continue;
                }
            }

            throw new InvalidParamsException(
                "Invalid parameter \"{$name}\": value does not match expected types.",
                ['parameter' => $name],
            );
        }

        if ($type instanceof ReflectionNamedType) {
            return $this->castNamed($type, $value, $name);
        }

        return $value;
    }

    private function castNamed(ReflectionNamedType $type, mixed $value, string $parameter): mixed
    {
        $name = $type->getName();

        if ($name === 'mixed') {
            return $value;
        }

        if ($type->isBuiltin()) {
            return match ($name) {
                'int' => $this->toInt($value, $parameter),
                'float' => $this->toFloat($value, $parameter),
                'bool' => $this->toBool($value, $parameter),
                'string' => $this->toString($value, $parameter),
                'array' => \is_array($value)
                    ? $value
                    : throw $this->invalid($parameter, 'array'),
                'object' => \is_object($value)
                    ? $value
                    : throw $this->invalid($parameter, 'object'),
                'iterable' => \is_iterable($value)
                    ? $value
                    : throw $this->invalid($parameter, 'iterable'),
                default => $value,
            };
        }

        if (\enum_exists($name)) {
            if ($value instanceof $name) {
                return $value;
            }

            if (\is_subclass_of($name, BackedEnum::class)) {
                try {
                    return $name::from($value);
                } catch (\Throwable) {
                    throw $this->invalid($parameter, $name);
                }
            }

            throw $this->invalid($parameter, $name);
        }

        if ($value instanceof $name) {
            return $value;
        }

        throw $this->invalid($parameter, $name);
    }

    /**
     * @return ReflectionNamedType[]
     */
    private function namedTypes(ReflectionType $type): array
    {
        if ($type instanceof ReflectionNamedType) {
            return [$type];
        }

        if ($type instanceof ReflectionUnionType) {
            return \array_values(\array_filter(
                $type->getTypes(),
                static fn (ReflectionType $candidate): bool => $candidate instanceof ReflectionNamedType,
            ));
        }

        return [];
    }

    private function toInt(mixed $value, string $parameter): int
    {
        if (\is_int($value)) {
            return $value;
        }

        if (\is_float($value) && \is_finite($value) && \floor($value) === $value) {
            return (int) $value;
        }

        if (\is_string($value) && \preg_match('/^-?\d+$/', $value) === 1) {
            $int = \filter_var($value, FILTER_VALIDATE_INT);
            if ($int !== false) {
                return $int;
            }
        }

        throw $this->invalid($parameter, 'integer');
    }

    private function toFloat(mixed $value, string $parameter): float
    {
        if (\is_int($value) || \is_float($value)) {
            return (float) $value;
        }

        if (\is_string($value) && \is_numeric($value)) {
            return (float) $value;
        }

        throw $this->invalid($parameter, 'number');
    }

    private function toBool(mixed $value, string $parameter): bool
    {
        if (\is_bool($value)) {
            return $value;
        }

        if ($value === 0 || $value === 1 || $value === '0' || $value === '1') {
            return (bool) $value;
        }

        $filtered = \filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($filtered !== null) {
            return $filtered;
        }

        throw $this->invalid($parameter, 'boolean');
    }

    private function toString(mixed $value, string $parameter): string
    {
        if (\is_string($value)) {
            return $value;
        }

        if (\is_scalar($value)) {
            return (string) $value;
        }

        throw $this->invalid($parameter, 'string');
    }

    private function invalid(string $parameter, string $expected): InvalidParamsException
    {
        return new InvalidParamsException(
            "Invalid parameter \"{$parameter}\": expected {$expected}.",
            ['parameter' => $parameter, 'expected' => $expected],
        );
    }
}
