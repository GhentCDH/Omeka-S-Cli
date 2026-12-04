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
 * - outcomes: errors, warnings, outcomes (ok) and structural notes/sections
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

    public function debug(string $message, bool $eol = false): void
    {
        if ($this->isVerbose(self::DEBUG)) {
            $this->writer->info(UrlCredentials::redact($message), $eol);
        }
    }

    public function warn(string $message, bool $eol = false): void
    {
        if ($this->isVerbose(self::OUTCOMES)) {
            $this->writer->warn(UrlCredentials::redact($message), $eol);
        }
    }

    /**
     * Detail: why/where something happens (selected versions, download urls, ...).
     *
     * @param string $message The message
     * @param bool   $eol     Whether to end the line
     */
    public function info(string $message, bool $eol = false): void
    {
        if ($this->isVerbose(self::DETAIL)) {
            $this->writer->info(UrlCredentials::redact($message), $eol);
        }
    }

    /**
     * End a progress line started with info($message) (no eol): only when info() printed it, so
     * --quiet output gets no empty lines.
     */
    public function endLine(): void
    {
        if ($this->isVerbose(self::DETAIL)) {
            $this->writer->eol();
        }
    }

    /**
     * A neutral, structural narrative line (e.g. a deploy step), shown at the outcome tier.
     *
     * @param string $message The message
     * @param bool   $eol     Whether to end the line
     */
    public function note(string $message, bool $eol = false): void
    {
        if ($this->isVerbose(self::OUTCOMES)) {
            $this->writer->write(UrlCredentials::redact($message), $eol);
        }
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

    public function ok(string $message, bool $eol = false): void
    {
        if ($this->isVerbose(self::OUTCOMES)) {
            $this->writer->ok(UrlCredentials::redact($message), $eol);
        }
    }

    public function error(string $message, bool $eol = false): void
    {
        if ($this->isVerbose(self::OUTCOMES)) {
            $this->writer->error(UrlCredentials::redact($message), $eol);
        }
    }
}
