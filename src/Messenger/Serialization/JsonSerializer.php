<?php

namespace Ryra\Core\Messenger\Serialization;

/**
 * Message in JSON format: {"class": "<FQCN>", "properties": {...}} - used for messages exchanged with services outside of PHP.
 * Only rebuild the class marked JsonMessage. Constructor is called with parameter by name (supports readonly / promoted
 * property); property); The remaining public (non-readonly) properties are assigned later.
 */
class JsonSerializer implements SerializerInterface
{
    public const CONTENT_TYPE = 'application/json';

    public function decode(string $message): mixed
    {
        $data = json_decode($message, true, 64, JSON_THROW_ON_ERROR);
        $class = is_array($data) ? ($data['class'] ?? null) : null;
        $properties = is_array($data['properties'] ?? null) ? $data['properties'] : [];
        if (!is_string($class) || !class_exists($class) || !is_subclass_of($class, JsonMessage::class)) {
            throw new \UnexpectedValueException('Message JSON pointing to a class is not allowed: ' . (is_string($class) ? $class : gettype($class)));
        }

        $reflection = new \ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        $args = [];
        foreach ($constructor?->getParameters() ?? [] as $param) {
            $name = $param->getName();
            if (array_key_exists($name, $properties)) {
                $args[$name] = $properties[$name];
                unset($properties[$name]);
            } elseif (!$param->isDefaultValueAvailable() && !$param->allowsNull()) {
                throw new \UnexpectedValueException("Message JSON {$class} missing required attribute \"{$name}\".");
            }
        }
        $object = $reflection->newInstanceArgs($args);

        foreach ($properties as $key => $value) {
            if (!is_string($key) || !$reflection->hasProperty($key)) {
                continue; // strange field from sender: ignore instead of create dynamic attribute
            }
            $property = $reflection->getProperty($key);
            if ($property->isPublic() && !$property->isReadOnly() && !$property->isStatic()) {
                $property->setValue($object, $value);
            }
        }

        return $object;
    }

    public function encode(mixed $message): string
    {
        return json_encode([
            'class' => get_class($message),
            'properties' => get_object_vars($message),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
