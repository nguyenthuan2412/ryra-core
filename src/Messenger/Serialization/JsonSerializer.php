<?php

namespace Ryra\Core\Messenger\Serialization;

/**
 * Message dạng JSON: {"class": "<FQCN>", "properties": {...}} - dùng cho message trao đổi với service ngoài PHP.
 * Chỉ dựng lại class có đánh dấu JsonMessage. Constructor được gọi với tham số theo tên (hỗ trợ readonly / promoted
 * property); thuộc tính công khai còn lại (không readonly) được gán sau.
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
            throw new \UnexpectedValueException('Message JSON trỏ tới class không được phép: ' . (is_string($class) ? $class : gettype($class)));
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
                throw new \UnexpectedValueException("Message JSON {$class} thiếu thuộc tính bắt buộc \"{$name}\".");
            }
        }
        $object = $reflection->newInstanceArgs($args);

        foreach ($properties as $key => $value) {
            if (!is_string($key) || !$reflection->hasProperty($key)) {
                continue; // trường lạ từ bên gửi: bỏ qua thay vì tạo thuộc tính động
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
