<?php

namespace OSC\Cli;

/**
 * Ctrl-C (SIGINT), kill (SIGTERM) and a closed terminal (SIGHUP) end the run with exit() instead of
 * killing PHP, so its shutdown functions run: a temporary file is removed (OSC\Helper\TemporaryFile),
 * and a child process is stopped. The exit code is the shell's for a signal: 128 + its number.
 *
 * A process-wide policy, set once by the entry point. Without the pcntl extension, signals keep their
 * default action.
 */
final class Interrupts
{
    private const SIGNALS = ['SIGINT', 'SIGTERM', 'SIGHUP'];

    public static function exitOnInterrupt(): void
    {
        if (!function_exists('pcntl_async_signals')) {
            return;
        }
        pcntl_async_signals(true);
        foreach (self::SIGNALS as $name) {
            $signal = constant($name);
            pcntl_signal($signal, static fn () => exit(128 + $signal));
        }
    }
}
