<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Attributes;

use Attribute;

/**
 * Alias for JsonRpcController, focused on the namespace declaration.
 */
#[Attribute(Attribute::TARGET_CLASS)]
class JsonRpcNamespace extends JsonRpcController {}
