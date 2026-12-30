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
     * Whether the JSON document has been written, or failed to be.
     *
     * @var bool
     */
    private bool $answered = false;

    /**
     * Whether nobody reads the JSON document.
     *
     * @var bool
     */
    private bool $unread = false;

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
        $this->answer(['data' => $data], 0);
    }

    /**
     * Report a success with data about the commands, whose descriptions and errors may not be UTF-8.
     *
     * A default value that JSON cannot hold, such as an enum without values, is null or 0 in it.
     *
     * @param  array<array-key, mixed> $data Data of the result
     * @return void
     * @throws JsonException           If the data cannot be encoded as JSON
     * @throws RuntimeException        If PCRE fails on the document
     * @throws TypeError               If the output has been closed
     * @throws WriteException          If the output does not take the document
     */
    public function description(array $data): void
    {
        $this->answer(['data' => $data], \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * Report a failure.
     *
     * @param  string                  $message Why it failed
     * @param  array<array-key, mixed> $errors  Details for JSON
     * @return void
     * @throws JsonException           If the message cannot be encoded as JSON
     * @throws RuntimeException        If PCRE fails on the message
     * @throws TypeError               If the output or the error output has been closed
     * @throws WriteException          If the output does not take the document
     */
    public function failure(string $message, array $errors = []): void
    {
        $problem = null;
        try {
            $this->answerError($message, $errors);
        } catch (Throwable $exception) {
            if ($this->answered) {
                throw $exception;
            }
            // The reason of the failure matters more than its details, whose jsonSerialize() can throw anything.
            $this->answerError($message, []);
            $problem = 'The details of the error cannot be encoded as JSON: ' . $exception->getMessage();
        }

        $this->say(new Text($message, Style::Red));
        if ($problem !== null) {
            $this->say($problem);
        }
    }

    /**
     * Report an exception with its stack trace and the exceptions that caused it.
     *
     * @param  Throwable        $exception Exception that ended the run
     * @return void
     * @throws JsonException    If the details cannot be encoded as JSON
     * @throws RuntimeException If PCRE fails on a text
     * @throws TypeError        If the output or the error output has been closed
     * @throws WriteException   If the output does not take the document
     */
    public function exception(Throwable $exception): void
    {
        $details = ExceptionDetail::of($exception);
        $this->answerError($details[0]['message'] === '' ? $details[0]['class'] : $details[0]['message'], ['exception' => $details]);

        foreach ($details as $position => $detail) {
            $this->say($position === 0 ? '' : 'Caused by ', new Text($detail['class'] . ': ' . $detail['message'], Style::Red));
            foreach ([$detail['file'], ...$detail['trace']] as $place) {
                $this->say('  ', $place);
            }
        }
    }

    /**
     * Write the JSON document for an error that PHP does not let anybody catch, unless there is one already.
     *
     * Nothing goes to the error output: PHP writes its message there itself.
     *
     * @param  string           $message What happened
     * @return void
     * @throws JsonException    If the message cannot be encoded as JSON
     * @throws RuntimeException If PCRE fails on the message
     * @throws TypeError        If the output has been closed
     * @throws WriteException   If the output does not take the document
     */
    public function fatal(string $message): void
    {
        $this->answerError($message, []);
    }

    /**
     * Write a line to the error output that is not the reason of a failure.
     *
     * @param  string           $line Line to write
     * @return void
     * @throws RuntimeException If PCRE fails on the line
     * @throws TypeError        If the error output has been closed
     */
    public function note(string $line): void
    {
        $this->say($line);
    }

    /**
     * Tell whether a run ended because nobody reads the output of the process any more.
     *
     * A command can write to pipes and files of its own, whose errors look the same.
     *
     * @param  Throwable $exception Exception that ended the run
     * @return bool
     */
    public function isUnread(Throwable $exception): bool
    {
        if ($this->flags->json || !self::isBrokenPipe($exception)) {
            return $this->unread;
        }

        try {
            // If this works, the command has lost another pipe, and the empty line sets off its last output.
            $this->output->line();

            return false;
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Tell whether nobody reads the output of the process any more, after it has failed to take a text.
     *
     * @return bool
     */
    public function isGone(): bool
    {
        try {
            $this->output->line();

            return false;
        } catch (Throwable $exception) {
            return self::isBrokenPipe($exception);
        }
    }

    /**
     * Tell whether the output of the process is for a JSON document.
     *
     * @return bool
     */
    public function isJson(): bool
    {
        return $this->flags->json;
    }

    /**
     * Write a text to the error output, such as what other code has printed, unless the application has closed it.
     *
     * @param  string $printed Text to write
     * @return void
     */
    public function move(string $printed): void
    {
        $text = trim($printed, "\n");
        if ($text !== '') {
            try {
                $this->say($text);
            } catch (Throwable) {
                // The application has closed the error output.
            }
        }
    }

    /**
     * Whether an exception, or one that caused it, says that whoever read a stream, such as `head`, is gone.
     *
     * @param  Throwable $exception Exception to look at
     * @return bool
     */
    private static function isBrokenPipe(Throwable $exception): bool
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            // The number of EPIPE.
            if ($cause instanceof WriteException && str_contains($cause->getMessage(), ' errno=32 ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Write a line to the error output, or nothing if it does not take it: there is nobody to tell then.
     *
     * @param  string|Text      ...$parts Parts of the line
     * @return void
     * @throws RuntimeException If PCRE fails on a part
     * @throws TypeError        If the error output has been closed
     */
    private function say(string|Text ...$parts): void
    {
        try {
            $this->errors->line(...$parts);
        } catch (WriteException) {
            // The exit code and the JSON document do not depend on it.
        }
    }

    /**
     * Write the JSON document of an error.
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
        $this->answer(['error' => $errors === [] ? ['message' => $message] : ['message' => $message, 'errors' => $errors]], \JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Write the JSON document, if JSON was asked for and there is none yet.
     *
     * @param  array<string, mixed> $document Document to write
     * @param  int                  $flags    More flags for json_encode()
     * @return void
     * @throws JsonException        If it cannot be encoded as JSON
     * @throws RuntimeException     If PCRE fails on the document
     * @throws TypeError            If the output has been closed
     * @throws WriteException       If the output does not take the document
     */
    private function answer(array $document, int $flags): void
    {
        if (!$this->flags->json || $this->answered) {
            return;
        }

        // The one control character that json_encode() leaves as it is. Output would write it as \x7f, which is not JSON.
        $json = str_replace("\x7f", '\u007f', json_encode($document, $flags | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR));
        try {
            $this->output->line($json);
        } catch (WriteException $exception) {
            $this->unread = self::isBrokenPipe($exception);

            throw $exception;
        } finally {
            // Not before the line: if PHP runs out of memory there, fatal() must still answer.
            $this->answered = true;
        }
    }
}
