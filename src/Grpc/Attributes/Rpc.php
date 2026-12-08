<?php

namespace Ryra\Core\Grpc\Attributes;

use Attribute;

/**
 * Customize an rpc.
 *
 * - name: rpc name in .proto (default is method name with first letter capitalized).
 * - request / response: class message, required when the parameter/return type is iterable (stream).
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class Rpc
{
    public function __construct(
        public readonly ?string $name = null,
        public readonly ?string $request = null,
        public readonly ?string $response = null,
        public readonly ?string $comment = null,
    ) {}
}
