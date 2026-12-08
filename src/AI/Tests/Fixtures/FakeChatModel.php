<?php

namespace Ryra\Core\AI\Tests\Fixtures;

use Ryra\Core\AI\ChatOptions;
use Ryra\Core\AI\Prompt;
use Ryra\Core\AI\Response\ChatResponse;
use Ryra\Core\Contracts\AI\ChatModel;

/**
 * The mock model returns built-in responses one at a time, used for testing
 * tool loop without calling outside the network.
 */
class FakeChatModel implements ChatModel
{
    /**
     * @var array<int, Prompt> Prompt of each call, to test and check again.
     */
    public array $received = [];

    /**
     * @param array<int, ChatResponse> $responses
     */
    public function __construct(protected array $responses = [])
    {
    }

    public function call(Prompt $prompt, ?ChatOptions $options = null): ChatResponse
    {
        $this->received[] = $prompt->clone();

        return array_shift($this->responses) ?? new ChatResponse('out of built-in responses');
    }

    public function name(): string
    {
        return 'fake';
    }

    public function defaultModel(): string
    {
        return 'fake-model';
    }
}
