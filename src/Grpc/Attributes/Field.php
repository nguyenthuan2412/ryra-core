<?php

namespace Ryra\Core\Grpc\Attributes;

use Attribute;
use Ryra\Core\Grpc\Protobuf\Type;

/**
 * Customize a field of the message.
 *
 * - number: field number (tag). If left blank, enter the next number in the order of declaration.
 *   It is recommended to always set a fixed number to maintain compatibility when adding/removing fields.
 * - type: proto type (Type::Int32, Type::Sint64, ...) or class message/enum.
 *   With an array property, this is the type of each element (repeated) or value type (map).
 * - key: set when the field is a map, is the type of the key (Type::String, Type::Int64, ...).
 * - name: field name in .proto (default is snake_case of property name).
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class Field
{
    public function __construct(
        public readonly ?int $number = null,
        public readonly Type|string|null $type = null,
        public readonly Type|null $key = null,
        public readonly ?string $name = null,
        public readonly bool $deprecated = false,
        public readonly ?string $comment = null,
    ) {}
}
