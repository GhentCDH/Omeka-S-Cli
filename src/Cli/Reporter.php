<?php

namespace OSC\Cli;

use Ahc\Cli\Output\Writer;
use OSC\Helper\UrlCredentials;

/**
 * Messages for the user, filtered by verbosity and written to their own stream (stderr), so they
 * never mix with the data a command prints on stdout.
 *
 * Verbosity levels (one scale for every command; the Application computes the level from -q, -v and
 * --verbosity) and the methods that print at each, a level printing everything below it too:
 *
 * - 0 QUIET:    error() (always printed)
 * - 1 OUTCOMES: warning(), success(), note(), section(), heading()
 * - 2 DETAIL:   info(): why/where (selected versions, download urls, ...); every command's default level
 * - 3 VERBOSE:  info() of a nested command (-v)
 * - 4 DEBUG:    debug() (-vv)
 *
 * A nested command is one another command runs (blueprint:deploy's sub-commands, in process or in a
 * child process): its outcomes show like its parent's, its detail only from VERBOSE, so the parent's
 * default output stays an overview.
 *
 * Every message hides the credentials of a URL (UrlCredentials::redact()).
 *
 * Colour marks status only: success green, warnings yellow, errors red, a step's result green (done)
 * or red (failed), debug dim; note and info are plain. The writer's colouriser decides whether colour
 * is used at all (StreamColor, --color).
 */
class Reporter
{
    public const QUIET = 0;
    public const OUTCOMES = 1;
    public const DETAIL = 2;
    public const VERBOSE = 3;
    public const DEBUG = 4;

    /** Dim in the terminal's own foreground colour (adhocore's 'comment' is dim white, unreadable on light backgrounds). */
    private const DIM = ['fg' => 39, 'mod' => 2];

    private static ?Writer $stderrWriter = null;

    /**
     * @param Writer   $writer   Where messages go
     * @param \Closure $level    Closure(): int, the current verbosity level, read on every message
     * @param bool     $isNested Whether the messages are a nested command's: its info() needs VERBOSE
     */
    public function __construct(
        private readonly Writer $writer,
        private readonly \Closure $level,
        private readonly bool $isNested = false,
    ) {
    }

    /** The one stderr writer of this process (no file handle opened per message). */
    public static function stderrWriter(): Writer
    {
        return self::$stderrWriter ??= new Writer('php://stderr', new StreamColor(STDERR));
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
     * Debug output, only shown with -vv (DEBUG). With $work: a step line, see info().
     *
     * @param string          $message The message (a step without trailing ellipsis)
     * @param \Closure|null   $work    The work of a step
     * @param string|\Closure $done    The text that ends a step line, or Closure(mixed $result): string
     * @return mixed The result of $work, or null
     */
    public function debug(string $message, ?\Closure $work = null, string|\Closure $done = 'done'): mixed
    {
        return $this->message(self::DEBUG, 'dim', $message, $work, $done);
    }

    public function warning(string $message): void
    {
        $this->message(self::OUTCOMES, 'warn', $message);
    }

    /**
     * Detail: why/where something happens (selected versions, download urls, ...), shown at DETAIL, or
     * at VERBOSE in a nested command.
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
        return $this->message($this->isNested ? self::VERBOSE : self::DETAIL, 'plain', $message, $work, $done);
    }

    /** A neutral, structural narrative line (e.g. a deploy step), shown at the outcome tier. */
    public function note(string $message): void
    {
        $this->message(self::OUTCOMES, 'plain', $message);
    }

    /**
     * A section header, shown at the outcome tier: a blank line, the title in bold, and an optional
     * status (on the same line) and detail (on the next line), both dim.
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
            $this->write('dim', " — {$status}");
        }
        $this->writer->eol();
        if ($detail !== null && $detail !== '') {
            $this->write('dim', "  {$detail}", true);
        }
    }

    /**
     * A top-level heading above a group of sections, shown at the outcome tier: a blank line, the
     * title in bold and a dim rule underneath.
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
        $this->write('dim', str_repeat('─', mb_strlen($title)), true);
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
     * @param string               $style How it looks, see paint()
     * @param \Closure|null        $work  The work of a step
     * @param string|\Closure      $done  The text that ends a step line
     */
    private function message(int $tier, string $style, string $message, ?\Closure $work = null, string|\Closure $done = 'done'): mixed
    {
        $isShown = $this->isVerbose($tier);
        if ($work === null) {
            if ($isShown) {
                $this->write($style, UrlCredentials::redact($message), true);
            }
            return null;
        }

        if ($isShown) {
            $this->write($style, UrlCredentials::redact($message) . ' ... ');
        }
        try {
            $result = $work();
        } catch (\Throwable $e) {
            if ($isShown) {
                $this->write('error', 'failed', true);
            }
            throw $e;
        }
        if ($isShown) {
            $doneText = $done instanceof \Closure ? $done($result) : $done;
            $this->write('ok', UrlCredentials::redact($doneText), true);
        }
        return $result;
    }

    /**
     * Write $text in $style, through the writer's colouriser (which leaves it plain without colour).
     *
     * @param string $style 'plain', 'dim', or adhocore's 'ok', 'warn', 'error'
     */
    private function write(string $style, string $text, bool $eol = false): void
    {
        $colorizer = $this->writer->colorizer();
        $painted = match ($style) {
            'plain' => $text,
            'dim' => $colorizer->line($text, self::DIM),
            default => $colorizer->{$style}($text),
        };
        $this->writer->raw($eol ? $painted . PHP_EOL : $painted);
    }
}
