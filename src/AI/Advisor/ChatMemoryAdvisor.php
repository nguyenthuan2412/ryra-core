<?php

namespace Ryra\Core\AI\Advisor;

use Closure;
use Ryra\Core\AI\Message\Message;
use Ryra\Core\AI\Message\SystemMessage;
use Ryra\Core\AI\Response\ChatResponse;
use Ryra\Core\Contracts\AI\ChatMemory;

/**
 * Load conversation history into the prompt before sending, and save the new session after
 * get feedback.
 *
 * Thanks to this advisor, the business layer only needs to send the latest question that the model still remembers
 * get the entire conversation flow.
 */
class ChatMemoryAdvisor extends BaseAdvisor
{
    public function __construct(
        protected ChatMemory $memory,
        protected string $conversationId,
    ) {
        // Run closest to the model so that the history is loaded after other advisors have
        // Completed editing of the current turn's prompt.
        $this->order = 80;
    }

    public function advise(ChatRequest $request, Closure $next): ChatResponse
    {
        $history = $this->memory->messages($this->conversationId);

        // Take only the dialogue: system instructions are available in the current turn.
        $history = array_values(array_filter(
            $history,
            static fn (Message $message): bool => !$message instanceof SystemMessage,
        ));

        $turn = $request->prompt->conversation();
        $request->prependHistory($history);

        $response = $next($request);

        $this->memory->add($this->conversationId, ...$turn, ...[$response->toMessage()]);

        return $response;
    }
}
