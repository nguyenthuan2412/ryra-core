<?php

namespace Ryra\Core\AI\Response;

enum FinishReason: string
{
    /** The model finished responding normally. */
    case Stop = 'stop';

    /** Max_tokens ceiling hit - response cut off midway. */
    case Length = 'length';

    /** The model requested to call the tool and is waiting for the results. */
    case ToolCalls = 'tool_calls';

    /** Model declined to answer for safety reasons. */
    case Refusal = 'refusal';

    /** Blocked by the provider's content filter. */
    case ContentFilter = 'content_filter';

    case Unknown = 'unknown';

    /**
     * Standardize the stop reasons of each supplier into a common set.
     */
    public static function normalize(?string $reason): self
    {
        return match ($reason) {
            'end_turn', 'stop', 'STOP', 'stop_sequence' => self::Stop,
            'max_tokens', 'length', 'MAX_TOKENS' => self::Length,
            'tool_use', 'tool_calls', 'function_call' => self::ToolCalls,
            'refusal' => self::Refusal,
            'content_filter', 'SAFETY', 'RECITATION', 'PROHIBITED_CONTENT' => self::ContentFilter,
            default => self::Unknown,
        };
    }

    /**
     * Feedback is interrupted and should not be considered complete.
     */
    public function isTruncated(): bool
    {
        return $this === self::Length;
    }
}
