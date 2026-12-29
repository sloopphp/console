<?php

declare(strict_types=1);

namespace Sloop\Console;

use JsonException;
use RuntimeException;
use Sloop\Terminal\Output;
use Sloop\Terminal\Style;
use Sloop\Terminal\Text;
use Sloop\Terminal\WriteException;
use Throwable;
use TypeError;

/**
 * Tells how a run ended, to people or as one JSON document.
 *
 * With JSON, the output has the document and nothing else. Whatever is meant
 * for people goes to the error output.
 *
 * @internal Used by Runner.
 */
final class Reporter
{
    /**
     * Where the lines for people go that are not errors.
     *
     * @var Output
     */
    public readonly Output $lines;

    /**
     * Output of the process.
     *
     * @var Output
     */
    private readonly Output $output;

    /**
     * Error output of the process.
     *
     * @var Output
     */
    private readonly Output $errors;

    /**
     * Whether the JSON document has been written.
     *
     * @var bool
     */
    private bool $answered = false;

    /**
     * Create the reporter of a run.
     *
     * @param  resource    $output Output of the process
     * @param  resource    $errors Error output of the process
     * @param  GlobalFlags $flags  Whether to print JSON and to use colors
     * @throws TypeError   If one of them is not an open stream
     */
    public function __construct(mixed $output, mixed $errors, private readonly GlobalFlags $flags)
    {
        $this->output = new Output($output, $flags->colors);
        $this->errors = new Output($errors, $flags->colors);
        $this->lines  = $flags->json ? $this->errors : $this->output;
    }

    /**
     * Report a success. Without JSON, the command has said what there is to say.
     *
     * @param  array<array-key, mixed>|null $data Data of the result
     * @return void
     * @throws JsonException                If the data cannot be encoded as JSON
     * @throws RuntimeException             If PCRE fails on the document
     * @throws TypeError                    If the output has been closed
     * @throws WriteException               If the output does not take the document
     */
    public function success(?array $data): void
    {
        if ($this->flags->json) {
            $this->answer(json_encode(['data' => $data], \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR));
        }
    }

    /**
     * Report a failure.
     *
     * @param  string                  $message Why it failed
     * @param  array<array-key, mixed> $errors  Details for JSON
     * @return void
     * @throws JsonException           If the details cannot be encoded as JSON
     * @throws RuntimeException        If PCRE fails on the message
     * @throws TypeError               If the output or the error output has been closed
     * @throws WriteException          If one of them does not take the report
     */
    public function failure(string $message, array $errors = []): void
    {
        $this->answerError($message, $errors);
        $this->errors->line(new Text($message, Style::Red));
    }

    /**
     * Report an exception with its stack trace and the exceptions that caused it.
     *
     * @param  Throwable        $exception Exception that ended the run
     * @return void
     * @throws JsonException    If the details cannot be encoded as JSON
     * @throws RuntimeException If PCRE fails on a text
     * @throws TypeError        If the output or the error output has been closed
     * @throws WriteException   If one of them does not take the report
     */
    public function exception(Throwable $exception): void
    {
        $details = ExceptionDetail::of($exception);
        $this->answerError($details[0]['message'] === '' ? $details[0]['class'] : $details[0]['message'], ['exception' => $details]);

        foreach ($details as $position => $detail) {
            $this->errors->line($position === 0 ? '' : 'Caused by ', new Text($detail['class'] . ': ' . $detail['message'], Style::Red));
            foreach ([$detail['file'], ...$detail['trace']] as $place) {
                $this->errors->line('  ', $place);
            }
        }
    }

    /**
     * Write the JSON document for an error that PHP does not let anybody catch, unless there is one already.
     *
     * PHP has written the message to the error output itself.
     *
     * @param  string           $message Message of PHP
     * @return void
     * @throws JsonException    If the message cannot be encoded as JSON
     * @throws RuntimeException If PCRE fails on the message
     * @throws TypeError        If the output has been closed
     * @throws WriteException   If the output does not take the document
     */
    public function fatal(string $message): void
    {
        if (!$this->answered) {
            $this->answerError($message, []);
        }
    }

    /**
     * Write a line to the error output that is not the reason of a failure.
     *
     * @param  string           $line Line to write
     * @return void
     * @throws RuntimeException If PCRE fails on the line
     * @throws TypeError        If the error output has been closed
     * @throws WriteException   If the error output does not take the line
     */
    public function note(string $line): void
    {
        $this->errors->line($line);
    }

    /**
     * Write the JSON document of an error, if JSON was asked for.
     *
     * @param  string                  $message Why it failed
     * @param  array<array-key, mixed> $errors  Details, left out when empty
     * @return void
     * @throws JsonException           If the details cannot be encoded as JSON
     * @throws RuntimeException        If PCRE fails on the document
     * @throws TypeError               If the output has been closed
     * @throws WriteException          If the output does not take the document
     */
    private function answerError(string $message, array $errors): void
    {
        if ($this->flags->json) {
            $error = $errors === [] ? ['message' => $message] : ['message' => $message, 'errors' => $errors];
            $this->answer(json_encode(['error' => $error], \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR));
        }
    }

    /**
     * Write the JSON document.
     *
     * @param  string           $json Document, with everything outside ASCII escaped
     * @return void
     * @throws RuntimeException If PCRE fails on the document
     * @throws TypeError        If the output has been closed
     * @throws WriteException   If the output does not take the document
     */
    private function answer(string $json): void
    {
        $this->answered = true;
        // The one control character that json_encode() leaves as it is. Output would write it as \x7f, which is not JSON.
        $this->output->line(str_replace("\x7f", '\u007f', $json));
    }
}
