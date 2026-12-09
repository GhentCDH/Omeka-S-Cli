<?php

namespace OSC\Helper;

/**
 * Runs an external program to its end, streaming its output and its input.
 */
interface ProcessRunner
{
    /** Whether this PHP can start processes at all (hosts sometimes disable proc_open). */
    public function canRun(): bool;

    /**
     * Run $argv (no shell is involved: each element is one argument) and wait for it to end.
     *
     * @param string[]                 $argv     The program, then its arguments
     * @param \Closure(string):void|null $onOutput Gets the program's standard output, chunk by chunk, as it arrives
     * @param iterable<string>|null    $input    Fed to the program's standard input, item by item
     *
     * @throws \RuntimeException When the program can't be started
     */
    public function run(array $argv, ?\Closure $onOutput = null, ?iterable $input = null): ProcessResult;
}
