<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Controller;

use ReflectionMethod;
use Ryra\Core\JsonRpc\Attributes\JsonRpcController;
use Ryra\Core\JsonRpc\Attributes\JsonRpcMethod;

final class ControllerMethod
{
    public function __construct(
        public readonly string $name,
        public readonly string $controller,
        public readonly string $method,
        public readonly JsonRpcMethod $attribute,
        public readonly ReflectionMethod $reflection,
        public readonly ?JsonRpcController $controllerAttribute = null,
    ) {}
}
