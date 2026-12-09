<?php

namespace OSC\Helper;

/**
 * How a program run by a ProcessRunner ended: its exit code and (the start of) its standard error.
 */
final readonly class ProcessResult
{
    public function __construct(
        public int $exitCode,
        public string $stderr
    ) {
    }

    public function isSuccessful(): bool
    {
        return $this->exitCode === 0;
    }
}
