<?php

namespace Ryra\Core\ErrorHandler;

use Ryra\Core\ErrorHandler\ErrorRenderer\CliErrorRenderer;

class Handler
{
    /** Errors that end the script before an error handler can be called. */
    private const int FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR;

    private static bool $stopping = false;

    public function __construct()
    {
        // PHP prints nothing by itself: the errors are shown by the renderers. The level stays
        // E_ALL, because it is how the "@" operator tells that an error is suppressed.
        error_reporting(E_ALL);
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');
    }

    public function registerErrorHandler(): void
    {
        set_error_handler(static function (int $errno, string $errstr, ?string $errfile = null, ?int $errline = null) {
            if (!(error_reporting() & $errno)) {
                // Suppressed with "@": PHP keeps it for error_get_last().
                return false;
            }

            throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
        });

        register_shutdown_function(static fn () => self::handleShutdown(error_get_last()));
    }

    /**
     * Report the fatal error that stopped the script, if there is one.
     */
    private static function handleShutdown(?array $error): void
    {
        self::$stopping = true;

        // The last error may also be an old warning, suppressed with "@".
        if ($error !== null && $error['type'] & self::FATAL) {
            throw new \ErrorException($error['message'], 0, $error['type'], $error['file'], $error['line']);
        }
    }

    public function registerExceptionHandler(): void
    {
        set_exception_handler(self::handleException(...));
    }

    private static function handleException(\Throwable $throwable): void
    {
        CliErrorRenderer::render($throwable);

        // PHP would end with 0, a success for cron or CI. After a fatal error the code is already 255,
        // and calling exit() at that moment can block a process that uses Swoole.
        if (!self::$stopping) {
            exit(255);
        }
    }
}