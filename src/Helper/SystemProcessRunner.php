<?php

namespace OSC\Helper;

use RuntimeException;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

/**
 * Runs programs with symfony/process, streaming both ways.
 *
 * Output is handed on as it arrives and never collected: a database dump can be any size. Process::run()
 * with a callback would stream too, but also keeps every byte in a php://temp buffer that spills to
 * disk; getIterator() empties the buffers as it yields.
 */
final class SystemProcessRunner implements ProcessRunner
{
    /** The most of a program's standard error kept for its error message. */
    private const STDERR_LIMIT = 65536;

    public function canRun(): bool
    {
        return function_exists('proc_open');
    }

    public function run(array $argv, ?\Closure $onOutput = null, ?iterable $input = null): ProcessResult
    {
        // a program that can't be executed still "starts" and exits with 127 and nothing on stderr
        if (str_contains($argv[0], '/') && !is_executable($argv[0])) {
            throw new RuntimeException("Could not start '{$argv[0]}': it is not an executable file.");
        }

        $process = new Process($argv);
        // a dump or a load takes as long as it takes
        $process->setTimeout(null);
        if ($input !== null) {
            $process->setInput(is_array($input) ? new \ArrayIterator($input) : $input);
        }

        try {
            $process->start();
        } catch (ProcessException $e) {
            throw new RuntimeException("Could not start '{$argv[0]}': {$e->getMessage()}", 0, $e);
        }

        $stderr = '';
        foreach ($process->getIterator() as $type => $chunk) {
            if ($type === Process::OUT) {
                $onOutput?->__invoke($chunk);
            } elseif (strlen($stderr) < self::STDERR_LIMIT) {
                $stderr .= substr($chunk, 0, self::STDERR_LIMIT - strlen($stderr));
            }
        }
        $process->wait();

        return new ProcessResult((int) $process->getExitCode(), trim($stderr));
    }
}
