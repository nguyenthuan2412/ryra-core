<?php

namespace Ryra\Core\Grpc\Metadata;

use Ryra\Core\Grpc\Protobuf\Type;

final class FieldMetadata
{
    /**
     * @param string|null $class Class message / enum / DateTime when type is Message, Enum or Timestamp.
     * @param Type|null $keyType Non-null means the field is map<keyType, type>.
     */
    public function __construct(
        public readonly string $property,
        public readonly string $protoName,
        public readonly int $number,
        public readonly Type $type,
        public readonly ?string $class,
        public readonly bool $repeated,
        public readonly ?Type $keyType,
        public readonly bool $nullable,
        public readonly bool $hasDefault,
        public readonly mixed $default,
        public readonly string $declaringClass,
        public readonly bool $deprecated = false,
        public readonly ?string $comment = null,
    ) {}

    public function isMap(): bool
    {
        return $this->keyType !== null;
    }

    /**
     * proto3 `optional`: scalar nullable with presence.
     */
    public function isOptional(): bool
    {
        return $this->nullable && !$this->repeated && !$this->isMap()
            && $this->type !== Type::Message && $this->type !== Type::Timestamp;
    }
}
