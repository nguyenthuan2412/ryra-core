<?php

namespace Ryra\Core\ErrorHandler\ErrorRenderer;

use Symfony\Component\VarDumper\Caster\ReflectionCaster;
use Ryra\Core\ErrorHandler\Exception\DumperException;
use Symfony\Component\VarDumper\Dumper\HtmlDumper;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Ryra\Core\Http\Response;
use Throwable;

class HtmlErrorRenderer
{

    public static function render(Throwable $exception): Response
    {
        if ($exception instanceof DumperException) {
            // Not shared between responses: a dumper writes its style and script only once.
            $dumper = new HtmlDumper();

            return Response::stream(static function () use ($exception, $dumper) {
                foreach ($exception->vars as $var) {
                    $cloner = new VarCloner();
                    $cloner->addCasters(ReflectionCaster::UNSET_CLOSURE_FILE_INFO);
                    $var = $cloner->cloneVar(var: $var);
                    ob_start();
                    $dumper->dump($var);
                    yield ob_get_clean();
                }
            })->setStatusCode(500);
        }

        // Not shared either: it holds the exception, and two requests may fail at the same time.
        $whoops = new \Whoops\Run;
        $whoops->allowQuit(false);
        $whoops->writeToOutput(false);
        $handler = new \Whoops\Handler\PrettyPageHandler();
        $handler->handleUnconditionally(true);
        $whoops->pushHandler($handler);

        $html = $whoops->handleException($exception);
        return Response::html($html)
            ->setStatusCode(500);
    }
}