<?php

namespace Ryra\Core\Grpc\Messages;

use Ryra\Core\Grpc\Attributes\Message;

/**
 * google.protobuf.Empty - used for rpc that does not accept parameters or returns void.
 */
#[Message(name: 'Empty', package: 'google.protobuf')]
final class EmptyMessage {}
