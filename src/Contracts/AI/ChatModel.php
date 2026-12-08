<?php

namespace Ryra\Core\Contracts\AI;

use Ryra\Core\AI\ChatOptions;
use Ryra\Core\AI\Prompt;
use Ryra\Core\AI\Response\ChatResponse;

interface ChatModel
{
    /**
     * Send a prompt to the supplier and receive a complete response.
     */
    public function call(Prompt $prompt, ?ChatOptions $options = null): ChatResponse;

    /**
     * Identifier name of the driver (claude, openai, gemini...).
     */
    public function name(): string;

    /**
     * The default driver model when prompted is not specified.
     */
    public function defaultModel(): string;
}
