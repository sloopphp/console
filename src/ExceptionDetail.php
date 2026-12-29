<?php

declare(strict_types=1);

namespace Sloop\Console;

use Throwable;

/**
 * Describes an exception for the person who ran the command.
 *
 * The values of arguments are left out: the output of a command can end up in
 * the log of a scheduler or of a CI job, and a value can be a password.
 *
 * @internal Used by Reporter.
 */
final class ExceptionDetail
{
    /**
     * Describe an exception and the exceptions that caused it, the outermost first.
     *
     * @param  Throwable                                                                                $exception Exception to describe
     * @return non-empty-list<array{class: string, message: string, file: string, trace: list<string>}>
     */
    public static function of(Throwable $exception): array
    {
        $details = [self::describe($exception)];
        while (($exception = $exception->getPrevious()) !== null) {
            $details[] = self::describe($exception);
        }

        return $details;
    }

    /**
     * Describe one exception without its causes.
     *
     * @param  Throwable                                                                $exception Exception to describe
     * @return array{class: string, message: string, file: string, trace: list<string>}
     */
    private static function describe(Throwable $exception): array
    {
        $trace = [];
        foreach ($exception->getTrace() as $frame) {
            $place = isset($frame['file'], $frame['line']) ? $frame['file'] . ':' . $frame['line'] : '[internal function]';
            // The name of an anonymous class goes on with a null byte and its file.
            $owner   = isset($frame['class']) ? explode("\0", $frame['class'])[0] . ($frame['type'] ?? '::') : '';
            $trace[] = $place . ' ' . $owner . $frame['function'] . '()';
        }

        return [
            'class'   => get_debug_type($exception),
            'message' => $exception->getMessage(),
            'file'    => $exception->getFile() . ':' . $exception->getLine(),
            'trace'   => $trace,
        ];
    }
}
