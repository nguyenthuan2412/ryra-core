<?php

namespace Ryra\Core\Grpc\Attributes;

use Attribute;

/**
 * Ignore property (not serialize) or method (not rpc).
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_METHOD)]
final class Ignore {}
