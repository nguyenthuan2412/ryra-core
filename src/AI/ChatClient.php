<?php

namespace Ryra\Core\AI;

use Closure;
use Generator;
use Ryra\Core\AI\Advisor\ChatRequest;
use Ryra\Core\AI\Exceptions\AIException;
use Ryra\Core\AI\Message\Media;
use Ryra\Core\AI\Message\Message;
use Ryra\Core\AI\Message\Role;
use Ryra\Core\AI\Response\ChatResponse;
use Ryra\Core\AI\Response\FinishReason;
use Ryra\Core\AI\Response\StreamChunk;
use Ryra\Core\AI\Response\Usage;
use Ryra\Core\AI\Template\PromptTemplate;
use Ryra\Core\AI\Tool\ToolDefinition;
use Ryra\Core\AI\Tool\Toolbox;
use Ryra\Core\Contracts\AI\Advisor;
use Ryra\Core\Contracts\AI\ChatModel;
use Ryra\Core\Contracts\AI\StreamingChatModel;
use Ryra\Core\Macro\Macroable;
use Ryra\Core\Pipeline\Pipeline;

/**
 * String API for constructing and sending a conversation.
 *
 * Each time you call AI::chat(), a new instance will be created so you can use it freely
 * in a coroutine environment without fear of state confusion between requests.
 */
class ChatClient
{
    use Macroable;

    protected Prompt $prompt;

    protected ChatOptions $options;

    /**
     * The maximum number of rounds allowed for the model to call the tool, receive the results, and call again.
     * Prevents cases where the model repeats indefinitely.
     */
    protected int $maxToolIterations = 5;

    /**
     * @var array<int, Advisor>
     */
    protected array $advisors = [];

    /**
     * Data is shared between advisors in one call.
     *
     * @var array<string, mixed>
     */
    protected array $context = [];

    public function __construct(protected ChatModel $model)
    {
        $this->prompt = new Prompt();
        $this->options = ChatOptions::make();
    }

    public function system(string $content, bool $cacheable = false): static
    {
        $this->prompt->system($content, $cacheable);
        return $this;
    }

    /**
     * @param array<int, Media> $media
     */
    public function user(string $content, array $media = []): static
    {
        $this->prompt->user($content, $media);
        return $this;
    }

    public function assistant(string $content): static
    {
        $this->prompt->assistant($content);
        return $this;
    }

    /**
     * Construct speaking turns from variable samples.
     *
     * @param array<string, mixed> $variables
     */
    public function template(PromptTemplate|string $template, array $variables = [], Role $role = Role::User): static
    {
        $template = $template instanceof PromptTemplate ? $template : PromptTemplate::make($template);
        $content = $template->render($variables);

        return match ($role) {
            Role::System => $this->system($content),
            Role::Assistant => $this->assistant($content),
            default => $this->user($content),
        };
    }

    /**
     * Attach arbitrary data to the advisor used in this call.
     */
    public function context(string $key, mixed $value): static
    {
        $this->context[$key] = $value;
        return $this;
    }

    public function message(Message ...$messages): static
    {
        $this->prompt->add(...$messages);
        return $this;
    }

    /**
     * Preload conversation history (eg from DB).
     *
     * @param array<int, Message> $messages
     */
    public function history(array $messages): static
    {
        return $this->message(...$messages);
    }

    public function prompt(Prompt $prompt): static
    {
        $this->prompt = $prompt;
        return $this;
    }

    public function model(string $model): static
    {
        $this->options->model($model);
        return $this;
    }

    public function maxTokens(int $maxTokens): static
    {
        $this->options->maxTokens($maxTokens);
        return $this;
    }

    public function temperature(float $temperature): static
    {
        $this->options->temperature($temperature);
        return $this;
    }

    public function topP(float $topP): static
    {
        $this->options->topP($topP);
        return $this;
    }

    /**
     * @param array<int, string> $stopSequences
     */
    public function stopSequences(array $stopSequences): static
    {
        $this->options->stopSequences($stopSequences);
        return $this;
    }

    public function effort(string $effort): static
    {
        $this->options->effort($effort);
        return $this;
    }

    public function thinking(bool $thinking = true): static
    {
        $this->options->thinking($thinking);
        return $this;
    }

    /**
     * @param array<int, ToolDefinition|object>|Toolbox $tools
     */
    public function tools(Toolbox|array $tools): static
    {
        $this->options->tools($tools);
        return $this;
    }

    public function toolChoice(string $choice): static
    {
        $this->options->toolChoice($choice);
        return $this;
    }

    /**
     * Force the model to return correct JSON according to the schema.
     *
     * @param array<string, mixed> $schema
     */
    public function schema(array $schema, string $name = 'response'): static
    {
        $this->options->responseSchema($schema, $name);
        return $this;
    }

    /**
     * @param array<string, mixed> $extra Provider-specific raw parameters.
     */
    public function extra(array $extra): static
    {
        $this->options->extra($extra);
        return $this;
    }

    public function options(ChatOptions $options): static
    {
        $this->options = $options;
        return $this;
    }

    public function maxToolIterations(int $iterations): static
    {
        if ($iterations < 1) {
            throw new AIException("maxToolIterations must be at least 1, {$iterations} given.");
        }

        $this->maxToolIterations = $iterations;
        return $this;
    }

    /**
     * Wrap this call with advisors: remember conversation, insert RAG context,
     * log, block prohibited content...
     */
    public function advisors(Advisor ...$advisors): static
    {
        array_push($this->advisors, ...$advisors);

        return $this;
    }

    /**
     * Send prompt. If the model requires calling the tool and the tool has a handler that can run
     * automatically executes and then sends the results back until the model gives an answer.
     */
    public function call(): ChatResponse
    {
        return $this->through(fn (ChatRequest $request): ChatResponse => $this->execute($request));
    }

    /**
     * Run the advisor sequence and then reach the final destination.
     *
     * @param Closure(ChatRequest): ChatResponse $destination
     */
    protected function through(Closure $destination): ChatResponse
    {
        $request = new ChatRequest($this->prompt, $this->options, $this->context);

        if ($this->advisors === []) {
            return $destination($request);
        }

        $advisors = $this->advisors;
        usort($advisors, static fn (Advisor $a, Advisor $b): int => $a->order() <=> $b->order());

        return (new Pipeline())
            ->send($request)
            ->through($advisors)
            ->via('advise')
            ->then($destination);
    }

    /**
     * Call model with tool loop.
     */
    protected function execute(ChatRequest $request): ChatResponse
    {
        $toolbox = $request->options->getTools();

        if ($toolbox === null || !$toolbox->hasExecutable()) {
            return $this->model->call($request->prompt, $request->options);
        }

        $prompt = $request->prompt->clone();
        $usage = new Usage();

        for ($iteration = 0; $iteration < $this->maxToolIterations; $iteration++) {
            $response = $this->model->call($prompt, $request->options);
            $usage = $usage->add($response->usage);

            if (!$response->hasToolCalls()) {
                return $this->withUsage($response, $usage);
            }

            $prompt->add($response->toMessage());

            foreach ($response->toolCalls as $call) {
                $prompt->add($toolbox->execute($call));
            }
        }

        throw new AIException(
            sprintf('Tool loop exceeded %d iterations without a final answer.', $this->maxToolIterations)
        );
    }

    public function text(): string
    {
        return $this->call()->text;
    }

    /**
     * @return array<string, mixed>
     */
    public function json(): array
    {
        return $this->call()->json();
    }

    /**
     * @return Generator<int, StreamChunk>
     */
    public function stream(): Generator
    {
        if (!$this->model instanceof StreamingChatModel) {
            throw new AIException(
                sprintf('Driver "%s" does not support streaming.', $this->model->name())
            );
        }

        // The generator cannot traverse the advisor chain because the advisor needs one
        // Complete ChatResponse for post-call processing. Report errors clearly instead
        // quietly ignore the advisor that the user has registered with.
        if ($this->advisors !== []) {
            throw new AIException(
                'stream() cannot run advisor. Use streamTo() if both streaming and advisor are needed.'
            );
        }

        return $this->model->stream($this->prompt, $this->options);
    }

    /**
     * Stream but still returns the combined results at the end - convenient when just pushing the token out
     * WebSocket just needs to save the entire response.
     *
     * @param callable(StreamChunk):void $onChunk
     */
    public function streamTo(callable $onChunk): ChatResponse
    {
        return $this->through(function (ChatRequest $request) use ($onChunk): ChatResponse {
            if (!$this->model instanceof StreamingChatModel) {
                throw new AIException(
                    sprintf('Driver "%s" does not support streaming.', $this->model->name())
                );
            }

            $text = '';
            $last = null;

            foreach ($this->model->stream($request->prompt, $request->options) as $chunk) {
                $text .= $chunk->text;
                $last = $chunk;
                $onChunk($chunk);
            }

            return new ChatResponse(
                $text,
                $last?->toolCalls ?? [],
                $last?->usage ?? new Usage(),
                $last?->finishReason ?? FinishReason::Unknown,
                $request->options->getModel() ?? $this->model->defaultModel(),
                $this->model->name(),
            );
        });
    }

    public function getPrompt(): Prompt
    {
        return $this->prompt;
    }

    public function getOptions(): ChatOptions
    {
        return $this->options;
    }

    protected function withUsage(ChatResponse $response, Usage $usage): ChatResponse
    {
        return new ChatResponse(
            $response->text,
            $response->toolCalls,
            $usage,
            $response->finishReason,
            $response->model,
            $response->provider,
            $response->raw,
        );
    }
}
