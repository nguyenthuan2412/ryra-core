<?php

namespace Ryra\Core\ErrorHandler\Tests;

/**
 * Takes the place of the log service: prints in a script, and keeps the messages in a test.
 */
class FakeLog
{
    public static ?array $messages = null;
    public static ?\Throwable $failure = null;

    public function get(): static
    {
        return $this;
    }

    public function error(string|\Stringable $message): void
    {
        if (self::$failure !== null) {
            throw self::$failure;
        }

        if (self::$messages !== null) {
            self::$messages[] = $message;
            return;
        }

        echo 'LOG error ', $message instanceof \Throwable ? $message->getMessage() : $message, "\n";
    }
}
