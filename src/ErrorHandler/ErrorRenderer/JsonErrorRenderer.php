<?php

namespace Ryra\Core\ErrorHandler\ErrorRenderer;

use Ryra\Core\Coroutine\Exception\BatchException;
use Ryra\Core\Http\Response;
use Throwable;

class JsonErrorRenderer
{
    public static function render(Throwable $exception): Response
    {
        return Response::json(static::format($exception))
            ->setStatusCode(500)
            ->setEncodingOptions(JSON_PRETTY_PRINT);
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