<?php

namespace Ryra\Core\Process\Exceptions;

use RuntimeException;
use Ryra\Core\Process\ProcessResult;

class ProcessFailedException extends RuntimeException
{
    public function __construct(public readonly ProcessResult $result)
    {
        $message = "The command \"{$result->command()}\" failed with exit code {$result->exitCode()}.";

        if ($result->hasOutput()) {
            foreach (['Output' => $result->output(), 'Error output' => $result->errorOutput()] as $title => $text) {
                if (trim($text) !== '') {
                    $message .= "\n\n$title:\n" . trim($text);
                }
            }
        }

        parent::__construct($message, $result->exitCode() ?? 1);
    }
}
