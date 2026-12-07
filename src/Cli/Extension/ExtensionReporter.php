<?php

namespace OSC\Cli\Extension;

use OSC\Cli\Reporter as InternalReporter;
use OSC\Extension\Reporter;

/** The public Reporter: each call is one message line of the internal Reporter (stderr, verbosity-aware). */
final class ExtensionReporter implements Reporter
{
    public function __construct(private readonly InternalReporter $reporter)
    {
    }

    public function note(string $message): void
    {
        $this->reporter->note($message);
    }

    public function info(string $message): void
    {
        $this->reporter->info($message);
    }

    public function success(string $message): void
    {
        $this->reporter->success($message);
    }

    public function warning(string $message): void
    {
        $this->reporter->warning($message);
    }

    public function error(string $message): void
    {
        $this->reporter->error($message);
    }

    public function debug(string $message): void
    {
        $this->reporter->debug($message);
    }

    public function section(string $title, ?string $detail = null, ?string $status = null): void
    {
        $this->reporter->section($title, $detail, $status);
    }
}
