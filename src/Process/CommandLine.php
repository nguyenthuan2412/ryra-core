<?php

namespace Ryra\Core\Process;

use InvalidArgumentException;

/**
 * Splits a command into its arguments. No shell is involved: |, &&, > and $VAR are plain text.
 */
class CommandLine
{
    /**
     * Arguments are separated by spaces; '...' and "..." keep spaces together. A backslash escapes
     * a quote, a space or a backslash, and is kept before anything else (App\Models\User).
     *
     * @return list<string>
     */
    public static function parse(string $command): array
    {
        $part = <<<'REGEX'
            '(?<single>[^']*)'
            | "(?<double>[^"\\]*+(?:\\.[^"\\]*+)*+)"
            | \\(?<escaped>[\s"'\\])
            | (?<plain>[^\s"'\\]+|\\)
            REGEX;

        $arguments = [];
        $offset = 0;
        $length = strlen($command);

        while (($offset += strspn($command, " \t\r\n\v\f", $offset)) < $length) {
            $argument = '';

            while (preg_match("/\\G(?:$part)/xs", $command, $match, PREG_UNMATCHED_AS_NULL, $offset)) {
                $argument .= $match['single']
                    ?? $match['escaped']
                    ?? $match['plain']
                    ?? preg_replace('/\\\\(["\\\\])/', '$1', $match['double']);
                $offset += strlen($match[0]);
            }

            if ($offset < $length && !ctype_space($command[$offset])) {
                throw new InvalidArgumentException("A quote is not closed in the command: $command");
            }

            $arguments[] = $argument;
        }

        return $arguments;
    }
}
