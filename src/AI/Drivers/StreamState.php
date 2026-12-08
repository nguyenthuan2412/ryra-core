<?php

namespace Ryra\Core\AI\Drivers;

use Ryra\Core\AI\Response\FinishReason;
use Ryra\Core\AI\Response\ToolCall;
use Ryra\Core\AI\Response\Usage;

/**
 * Status accumulates while streaming.
 *
 * The tool's parameters are sent by the provider into many separate JSON pieces,
 * You have to collect enough to decode - that's why you need to keep state throughout the stream.
 */
class StreamState
{
    /**
     * @var array<int|string, array{id: string, name: string, arguments: string, metadata: array}>
     */
    protected array $pendingToolCalls = [];

    protected string $text = '';

    /**
     * The sub-content block must be returned intact the next time (eg. thinking + Claude's signature when calling the tool).
     *
     * @var array<int|string, array<string, mixed>>
     */
    protected array $blocks = [];

    protected ?FinishReason $finishReason = null;

    protected Usage $usage;

    public function __construct()
    {
        $this->usage = new Usage();
    }

    public function appendText(string $text): static
    {
        $this->text .= $text;
        return $this;
    }

    public function text(): string
    {
        return $this->text;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function openToolCall(int|string $index, string $id, string $name, array $metadata = []): static
    {
        $this->pendingToolCalls[$index] = [
            'id' => $id,
            'name' => $name,
            'arguments' => '',
            'metadata' => $metadata,
        ];

        return $this;
    }

    public function appendToolArguments(int|string $index, string $partial): static
    {
        if (!isset($this->pendingToolCalls[$index])) {
            $this->openToolCall($index, '', '');
        }

        $this->pendingToolCalls[$index]['arguments'] .= $partial;
        return $this;
    }

    /**
     * Added late information (OpenAI sends id/name in the first chunk, may be missing).
     */
    public function fillToolCall(int|string $index, ?string $id = null, ?string $name = null): static
    {
        if (!isset($this->pendingToolCalls[$index])) {
            $this->openToolCall($index, $id ?? '', $name ?? '');
            return $this;
        }

        if ($id !== null && $id !== '') {
            $this->pendingToolCalls[$index]['id'] = $id;
        }

        if ($name !== null && $name !== '') {
            $this->pendingToolCalls[$index]['name'] = $name;
        }

        return $this;
    }

    /**
     * @param array<string, mixed> $block
     */
    public function openBlock(int|string $index, array $block): static
    {
        $this->blocks[$index] = $block;
        return $this;
    }

    public function appendToBlock(int|string $index, string $field, string $partial): static
    {
        if (isset($this->blocks[$index])) {
            $this->blocks[$index][$field] = ($this->blocks[$index][$field] ?? '') . $partial;
        }

        return $this;
    }

    /**
     * Get the collected blocks (in order) and remove them from the state.
     *
     * @return array<int, array<string, mixed>>
     */
    public function takeBlocks(): array
    {
        $blocks = array_values($this->blocks);
        $this->blocks = [];

        return $blocks;
    }

    public function usage(Usage $usage): static
    {
        $this->usage = $this->usage->add($usage);
        return $this;
    }

    public function getUsage(): Usage
    {
        return $this->usage;
    }

    public function finishReason(FinishReason $reason): static
    {
        $this->finishReason = $reason;
        return $this;
    }

    public function getFinishReason(): FinishReason
    {
        return $this->finishReason ?? FinishReason::Unknown;
    }

    /**
     * @return array<int, ToolCall>
     */
    public function toolCalls(): array
    {
        $calls = [];

        foreach ($this->pendingToolCalls as $pending) {
            if ($pending['name'] === '') {
                continue;
            }

            $arguments = json_decode($pending['arguments'] === '' ? '{}' : $pending['arguments'], true);

            $calls[] = new ToolCall(
                $pending['id'],
                $pending['name'],
                is_array($arguments) ? $arguments : [],
                $pending['metadata'] ?? [],
            );
        }

        return $calls;
    }

    public function hasToolCalls(): bool
    {
        return $this->pendingToolCalls !== [];
    }
}
