<?php

namespace OSC\Cli;

use Ahc\Cli\Helper\Normalizer;
use Ahc\Cli\Input\Command;
use InvalidArgumentException;
use LogicException;

/**
 * The options every command shares: their definitions and their values in this run.
 *
 * A general registry: it knows no option by name and gives no value a meaning. The Application declares
 * the options, lets this registry take them out of argv before a command is chosen (anywhere on the line,
 * also before the command name), and decides what the values mean. A value is, in this order: what the
 * command line gives, the option's environment variable (read when the value is asked for), or its
 * fixed default.
 */
final class GlobalOptions
{
    /** Environment values a switch takes as on, compared trimmed and lower-cased. */
    private const TRUTHY = ['1', 'true', 'yes', 'on'];

    /** @var array<string, GlobalOption> by name, in registration order */
    private array $options = [];

    /** @var array<string, GlobalOption> by flag */
    private array $byFlag = [];

    /** @var array<string, mixed> the values given on the command line, by name */
    private array $given = [];

    /** @throws LogicException For a flag that is already registered */
    public function add(GlobalOption $option): static
    {
        foreach ($option->flags() as $flag) {
            if (isset($this->byFlag[$flag])) {
                throw new LogicException("Global option {$flag} is already registered.");
            }
        }
        foreach ($option->flags() as $flag) {
            $this->byFlag[$flag] = $option;
        }
        $this->options[$option->name()] = $option;
        return $this;
    }

    /**
     * Take the global options out of $argv and keep their values.
     *
     * @param string[] $argv The program's argv; $argv[0], the program, is kept as is
     * @return string[] The rest, for the command; combined short flags split ('-qj' → '-j' when -q is global)
     * @throws InvalidArgumentException For a value option without a value, or a value its filter refuses
     */
    public function parse(array $argv): array
    {
        $program = array_slice($argv, 0, 1);
        $words = array_slice($argv, 1);
        // '--' ends the options: it and what follows are the command's, untouched
        $end = array_search('--', $words, true);
        $tail = $end === false ? [] : array_slice($words, $end);
        $words = (new Normalizer())->normalizeArgs($end === false ? $words : array_slice($words, 0, $end));

        $rest = [];
        for ($i = 0, $count = count($words); $i < $count; $i++) {
            $option = $this->byFlag[$words[$i]] ?? null;
            if ($option === null) {
                $rest[] = $words[$i];
            } elseif ($option->takesValue()) {
                $value = $words[$i + 1] ?? null;
                if ($value === null || str_starts_with($value, '-')) {
                    throw new InvalidArgumentException("Option '{$option->long()}' needs a value.");
                }
                $this->given[$option->name()] = $this->filtered($option, $value);
                $i++;
            } elseif ($option->isRepeatable()) {
                $this->given[$option->name()] = ($this->given[$option->name()] ?? 0) + 1;
            } else {
                $this->given[$option->name()] = true;
            }
        }
        return [...$program, ...$rest, ...$tail];
    }

    /**
     * The value of a global option: given on the command line, else its environment variable, else its default.
     *
     * @throws InvalidArgumentException For a name that is not registered
     */
    public function value(string $name): mixed
    {
        $option = $this->option($name);
        if (array_key_exists($name, $this->given)) {
            return $this->given[$name];
        }
        $env = $option->env() === null ? false : getenv($option->env());
        if ($env === false) {
            return $option->default();
        }
        return $option->takesValue()
            ? $this->filtered($option, $env)
            : in_array(strtolower(trim($env)), self::TRUTHY, true);
    }

    /** @throws InvalidArgumentException For a name that is not registered */
    public function wasGiven(string $name): bool
    {
        $this->option($name);
        return array_key_exists($name, $this->given);
    }

    /** @return GlobalOption[] In registration order */
    public function options(): array
    {
        return array_values($this->options);
    }

    /** @return string[] Every short and long flag */
    public function flags(): array
    {
        return array_keys($this->byFlag);
    }

    /**
     * This run's values written as flags again, for a child process (the reverse of parse()): a switch that
     * is on, a repeatable switch as often as it was given, a value option whose value is not its default.
     *
     * @param array<string, mixed> $overrides Values to use instead, by name (e.g. ['basePath' => '/var/www/omeka-s'])
     * @return string[]
     */
    public function arguments(array $overrides = []): array
    {
        $arguments = [];
        foreach ($this->options as $name => $option) {
            $value = array_key_exists($name, $overrides) ? $overrides[$name] : $this->value($name);
            if ($option->takesValue()) {
                if ($value !== null && $value !== $option->default()) {
                    array_push($arguments, $option->long(), (string) $value);
                }
            } elseif ($option->isRepeatable()) {
                array_push($arguments, ...array_fill(0, (int) $value, $option->long()));
            } elseif ($value === true) {
                $arguments[] = $option->long();
            }
        }
        return $arguments;
    }

    /**
     * Check that $command leaves the global options' flags alone: they are taken out of argv before the
     * command sees it.
     *
     * @throws InvalidArgumentException With the first flag it declares that a global option has
     */
    public function assertFlagsFree(Command $command): void
    {
        foreach ($command->allOptions() as $option) {
            foreach ([$option->short(), $option->long()] as $flag) {
                if (isset($this->byFlag[$flag])) {
                    throw new InvalidArgumentException("it declares {$flag}, a global option");
                }
            }
        }
    }

    /** @throws InvalidArgumentException For a name no option has */
    public function option(string $name): GlobalOption
    {
        return $this->options[$name] ?? throw new InvalidArgumentException("Unknown global option '{$name}'.");
    }

    private function filtered(GlobalOption $option, string $value): mixed
    {
        $filter = $option->filter();
        return $filter === null ? $value : $filter($value);
    }
}
