<?php

namespace Ryra\Core\ErrorHandler\ErrorRenderer;

use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\VarDumper\VarDumper;
use Ryra\Core\App;
use Ryra\Core\ErrorHandler\Exception\DumperException;
use Ryra\Core\Log\Log;

class CliErrorRenderer
{
    public static function render(\Throwable $throwable, OutputInterface $output = new ConsoleOutput()): void
    {
        if ($throwable instanceof DumperException) {
            foreach ($throwable->vars as $k => $v) {
                VarDumper::dump($v, is_int($k) ? 1 + $k : $k);
            }
            return;
        }

        try {
            Log::error($throwable);
        } catch (\Throwable $e) {
            // Without a log, the error must still be seen somewhere.
            error_log("$throwable\n\nThe error could not be logged: {$e->getMessage()}");
        }

        if (App::isProduction()) {
            return;
        }

        if ($throwable instanceof \ErrorException) {
            $errtype = match ($throwable->getSeverity()) {
                E_ERROR             => 'Fatal Error',
                E_WARNING           => 'Warning',
                E_PARSE             => 'Parse Error',
                E_NOTICE            => 'Notice',
                E_CORE_ERROR        => 'Core Error',
                E_CORE_WARNING      => 'Core Warning',
                E_COMPILE_ERROR     => 'Compile Error',
                E_COMPILE_WARNING   => 'Compile Warning',
                E_USER_ERROR        => 'Custom Error',
                E_USER_WARNING      => 'Custom Warning',
                E_USER_NOTICE       => 'Custom Notice',

                E_RECOVERABLE_ERROR => 'Recoverable Error',
                E_DEPRECATED        => 'Deprecated Warning',
                E_USER_DEPRECATED   => 'User Deprecated Warning',
                default             => 'Unknown Error'
            };
        } else {
            $errtype = get_class($throwable);
        }

        $errline = $throwable->getLine();
        $lines = [
            self::style($errtype, 'bg=red;options=bold'),
            '',
            self::style($throwable->getMessage(), 'options=bold'),
            '',
            'at ' . self::style("{$throwable->getFile()}:{$errline}", 'fg=yellow'),
        ];

        // The code of an eval() has no file.
        $data = is_file($throwable->getFile()) ? file($throwable->getFile()) : [];
        $endLine = min(count($data), $errline + 5);
        $width = strlen((string) $endLine);
        for ($line = max(1, $errline - 5); $line <= $endLine; $line++) {
            $code = str_pad((string) $line, $width, ' ', STR_PAD_LEFT) . '|' . str_replace("\t", '    ', rtrim($data[$line - 1]));
            $lines[] = $line === $errline ? self::style("≫  $code", 'fg=red') : self::style("   $code", 'fg=white');
        }
        if ($data === []) {
            $lines[] = '';
        }
        $lines[] = '';

        $backtrace = array_slice($throwable->getTrace(), 0, 3);
        if ($backtrace !== []) {
            $lines[] = '   Exception trace:';
            foreach ($backtrace as $index => $trace) {
                $func = empty($trace['class']) ? $trace['function'] : "{$trace['class']}::{$trace['function']}";
                $lines[] = '';
                $lines[] = self::style('   ', 'fg=yellow') . self::style((string) ($index + 1), 'fg=cyan') . self::style("    $func", 'fg=yellow');
                if (!empty($trace['file']) && !empty($trace['line'])) {
                    $lines[] = self::style("        {$trace['file']}:{$trace['line']}", 'fg=white');
                }
            }
        }
        $lines[] = '';

        // One write, as other workers may print at the same time.
        $output->writeln(implode("\n", $lines));
    }

    /**
     * A text shown as it is, each line in the style: a style does not go over a new line.
     */
    private static function style(string $text, string $style): string
    {
        return implode("\n", array_map(
            static fn (string $line) => $line === '' ? '' : "<$style>" . OutputFormatter::escape($line) . '</>',
            explode("\n", $text),
        ));
    }
}
