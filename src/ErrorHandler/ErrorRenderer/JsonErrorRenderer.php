<?php

namespace Ryra\Core\ErrorHandler\ErrorRenderer;

use Ryra\Core\Coroutine\Exception\BatchException;
use Ryra\Core\Http\Response;
use Throwable;

class JsonErrorRenderer
{
    public static function render(Throwable $exception): Response
    {
        // A message may hold any bytes (a file name, an answer of a server): never fail on them.
        $json = json_encode(static::format($exception), JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);

        return Response::json($json, 500, json: true);
    }

    private static function format(Throwable $exception): array
    {
        $data = [
            'message'   => $exception->getMessage(),
            'exception' => get_class($exception),
            'file'      => $exception->getFile(),
            'line'      => $exception->getLine(),
            'trace'     => static::formatTrace($exception),
        ];

        if ($exception instanceof BatchException) {
            $data['coroutine_errors'] = array_map(
                static fn (Throwable $e) => static::format($e),
                $exception->getExceptions()
            );
        }

        return $data;
    }

    /**
     * Normalize the stack trace to always json_encode.
     *
     * `getTrace()` holds `args` for each frame — may contain resource/Closure/
     * object (e.g. socket when sending mail), causing json_encode to die with an error
     * "Type is not supported". Remove `args`, just keep file/line/function/class.
     */
    private static function formatTrace(Throwable $exception): array
    {
        return array_map(static function (array $frame): array {
            unset($frame['args']);
            return $frame;
        }, $exception->getTrace());
    }
}