<?php
namespace Tests\Database;

use OSC\Helper\ProcessResult;
use OSC\Helper\ProcessRunner;

/**
 * A process runner that runs nothing: it records every run (argv, the input it was given, and the
 * content of the defaults file the run was handed) and answers with scripted output.
 */
final class FakeProcessRunner implements ProcessRunner
{
    /** @var list<array{argv: string[], input: ?string, defaultsFile: ?string}> */
    public array $runs = [];

    /** @var list<array{matches: \Closure, stdout: string, exitCode: int, stderr: string}> */
    private array $answers = [];

    public function __construct(private readonly bool $canRun = true)
    {
    }

    /** Answer the runs whose argv $matches accepts (the first matching answer wins). */
    public function answer(\Closure $matches, string $stdout = '', int $exitCode = 0, string $stderr = ''): self
    {
        $this->answers[] = ['matches' => $matches, 'stdout' => $stdout, 'exitCode' => $exitCode, 'stderr' => $stderr];
        return $this;
    }

    /** Answer '<tool> --help' with $help. */
    public function answerHelp(string $tool, string $help): self
    {
        return $this->answer(fn (array $argv) => $argv[0] === $tool && ($argv[1] ?? null) === '--help', $help);
    }

    public function canRun(): bool
    {
        return $this->canRun;
    }

    public function run(array $argv, ?\Closure $onOutput = null, ?iterable $input = null): ProcessResult
    {
        $defaultsFile = null;
        $option = '--defaults-extra-file=';
        if (isset($argv[1]) && str_starts_with($argv[1], $option)) {
            $path = substr($argv[1], strlen($option));
            $defaultsFile = is_file($path) ? file_get_contents($path) : null;
        }
        $this->runs[] = [
            'argv' => $argv,
            'input' => $input === null ? null : implode('', is_array($input) ? $input : iterator_to_array($input, false)),
            'defaultsFile' => $defaultsFile,
        ];

        foreach ($this->answers as $answer) {
            if (($answer['matches'])($argv)) {
                if ($onOutput !== null && $answer['stdout'] !== '') {
                    $onOutput($answer['stdout']);
                }
                return new ProcessResult($answer['exitCode'], $answer['stderr']);
            }
        }
        return new ProcessResult(0, '');
    }

    /** @return list<string[]> the argv of every run that is not a '--help' */
    public function toolRuns(): array
    {
        return array_values(array_map(
            fn (array $run) => $run['argv'],
            array_filter($this->runs, fn (array $run) => ($run['argv'][1] ?? null) !== '--help')
        ));
    }
}
