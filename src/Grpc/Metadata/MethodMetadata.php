<?php

namespace Ryra\Core\Grpc\Metadata;

final class MethodMetadata
{
    /**
     * @param int|null $requestPosition Location of request parameter in PHP method.
     * @param int|null $contextPosition ServerContext parameter location (if any).
     */
    public function __construct(
        public readonly string $phpMethod,
        public readonly string $name,
        public readonly string $requestClass,
        public readonly string $responseClass,
        public readonly bool $clientStreaming,
        public readonly bool $serverStreaming,
        public readonly ?int $requestPosition,
        public readonly ?int $contextPosition,
        public readonly int $parameterCount,
        public readonly bool $returnsVoid = false,
        public readonly ?string $comment = null,
    ) {}
}
