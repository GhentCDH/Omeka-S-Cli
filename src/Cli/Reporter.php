<?php

namespace OSC\Cli;

use Ahc\Cli\Output\Writer;
use OSC\Helper\UrlCredentials;

/**
 * Messages for the user, filtered by verbosity and written to their own stream (stderr), so they
 * never mix with the data a command prints on stdout.
 *
 * Verbosity tiers: what each message needs to be shown.
 *
 * - quiet:    nothing but errors
 * - outcomes: also warnings, outcomes (success) and structural notes/sections
 * - detail:   also the info detail (why/where: selected versions, download urls, ...)
 * - debug:    also debug output
 *
 * Every message hides the credentials of a URL (UrlCredentials::redact()).
 */
class Reporter
{
    public const QUIET = 0;
    public const OUTCOMES = 1;
    public const DETAIL = 2;
    public const DEBUG = 3;

    private static ?Writer $stderrWriter = null;

    /**
     * @param Writer   $writer Where messages go
     * @param \Closure $level  Closure(): int, the current verbosity tier, read on every message
     */
    public function __construct(
        private readonly Writer $writer,
        private readonly \Closure $level,
    ) {
    }

    /** The one stderr writer of this process (no file handle opened per message). */
    public static function stderrWriter(): Writer
    {
        return self::$stderrWriter ??= new Writer('php://stderr');
    }

    /** The current verbosity tier. */
    public function level(): int
    {
        return (int) ($this->level)();
    }

    /**
     * Whether the current verbosity is (at least) the given tier.
     *
     * @param int $level One of the tier constants
     */
    public function isVerbose(int $level): bool
    {
        return $this->level() >= $level;
    }

    /**
     * Debug output, only shown with -v. With $work: a step line, see info().
     *
     * @param string          $message The message (a step without trailing ellipsis)
     * @param \Closure|null   $work    The work of a step
     * @param string|\Closure $done    The text that ends a step line, or Closure(mixed $result): string
     * @return mixed The result of $work, or null
     */
    public function debug(string $message, ?\Closure $work = null, string|\Closure $done = 'done'): mixed
    {
        return $this->message(self::DEBUG, 'info', $message, $work, $done);
    }

    public function warning(string $message): void
    {
        $this->message(self::OUTCOMES, 'warn', $message);
    }

    /**
     * Detail: why/where something happens (selected versions, download urls, ...).
     *
     * With $work it is a step line: "<message> ... " is printed, $work runs, and the line ends with the
     * done text ('done' unless chosen; a closure gets the result of $work). When $work throws, the
     * line ends with 'failed' and the exception passes on. When the tier hides the message, $work
     * still runs.
     *
     * @param string          $message The message (a step without trailing ellipsis)
     * @param \Closure|null   $work    The work of a step
     * @param string|\Closure $done    The text that ends a step line, or Closure(mixed $result): string
     * @return mixed The result of $work, or null
     */
    public function info(string $message, ?\Closure $work = null, string|\Closure $done = 'done'): mixed
    {
        return $this->message(self::DETAIL, 'info', $message, $work, $done);
    }

    /**
     * End a progress line started with info($message) (no eol): only when info() printed it, so
     * --quiet output gets no empty lines.
     *
     * @deprecated Write a step with info($message, work: ...) instead; removed with the last caller.
     */
    public function endLine(): void
    {
        if ($this->isVerbose(self::DETAIL)) {
            $this->writer->eol();
        }
    }

    /** A neutral, structural narrative line (e.g. a deploy step), shown at the outcome tier. */
    public function note(string $message): void
    {
        $this->message(self::OUTCOMES, 'write', $message);
    }

    /**
     * A section header, shown at the outcome tier: a blank line, the title in bold, and an optional
     * status (on the same line) and detail (on the next line), both dimmed.
     *
     * @param string      $title  The section title, e.g. 'Modules'
     * @param string|null $detail A subtitle line, e.g. what the section is about to do
     * @param string|null $status A short status after the title, e.g. 'nothing to do'
     */
    public function section(string $title, ?string $detail = null, ?string $status = null): void
    {
        if (!$this->isVerbose(self::OUTCOMES)) {
            return;
        }
        $this->writer->eol();
        $this->writer->boldCyan($title);
        if ($status !== null && $status !== '') {
            $this->writer->comment(" — {$status}");
        }
        $this->writer->eol();
        if ($detail !== null && $detail !== '') {
            $this->writer->comment("  {$detail}", true);
        }
    }

    /**
     * A top-level heading above a group of sections, shown at the outcome tier: a blank line, the
     * title in bold and a dimmed rule underneath.
     *
     * @param string $title The heading, e.g. 'Phase 1/2: Install core, modules and themes'
     */
    public function heading(string $title): void
    {
        if (!$this->isVerbose(self::OUTCOMES)) {
            return;
        }
        $this->writer->eol();
        $this->writer->bold($title, true);
        $this->writer->comment(str_repeat('─', mb_strlen($title)), true);
    }

    /** An outcome, shown at the outcome tier. */
    public function success(string $message): void
    {
        $this->message(self::OUTCOMES, 'ok', $message);
    }

    /** An error message: shown at every tier, also with --quiet. */
    public function error(string $message): void
    {
        $this->message(self::QUIET, 'error', $message);
    }

    /**
     * Print a message line at $tier in the writer's $style, or run a step (see info()).
     *
     * @param int                  $tier  The tier the message needs
     * @param string               $style The Writer method that writes it
     * @param \Closure|null        $work  The work of a step
     * @param string|\Closure      $done  The text that ends a step line
     */
    private function message(int $tier, string $style, string $message, ?\Closure $work = null, string|\Closure $done = 'done'): mixed
    {
        $isShown = $this->isVerbose($tier);
        if ($work === null) {
            if ($isShown) {
                $this->writer->{$style}(UrlCredentials::redact($message), true);
            }
            return null;
        }

        if ($isShown) {
            $this->writer->{$style}(UrlCredentials::redact($message) . ' ... ');
        }
        try {
            $result = $work();
        } catch (\Throwable $e) {
            if ($isShown) {
                $this->writer->{$style}('failed', true);
            }
            throw $e;
        }
        if ($isShown) {
            $doneText = $done instanceof \Closure ? $done($result) : $done;
            $this->writer->{$style}(UrlCredentials::redact($doneText), true);
        }
        return $result;
    }
}
