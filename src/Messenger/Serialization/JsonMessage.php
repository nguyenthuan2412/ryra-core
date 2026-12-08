<?php

namespace Ryra\Core\Messenger\Serialization;

/**
 * Mark messages going through the queue as JSON instead of PHP serialize, so the service is written in another language (Node, Go...)
 * read/send. Format: {"class": "<FQCN>", "properties": {...}}; content_type of AMQP message = application/json.
 *
 * Only classes with this mark will be reconstructed from JSON (preventing pushing arbitrary classes into the queue). Attributes must be data
 * pure (string, number, bool, null, array) - rebuild via constructor by parameter name.
 */
interface JsonMessage
{
}
