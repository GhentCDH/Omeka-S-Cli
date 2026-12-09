<?php

namespace OSC\Cli;

use Ahc\Cli\Helper\OutputHelper;
use Ahc\Cli\Input\Command;

use function Ahc\Cli\t;

/**
 * adhocore's help output plus a "Global options" section: the options every command shares, declared by
 * the Application, listed once after a command's own options (or after the command list).
 */
class HelpWriter extends OutputHelper
{
    /**
     * The "Global options" section: the registry's visible options, then the command's -h and -V (each
     * command declares those itself in adhocore, but they mean the same everywhere).
     */
    public function showGlobalOptionsHelp(GlobalOptions $globalOptions, Command $command, string $footer = ''): static
    {
        $items = [];
        foreach ($globalOptions->options() as $option) {
            if (!$option->isHidden()) {
                $items[] = new PlainOption(implode(' ', $option->flags()), $this->globalOptionDescription($option));
            }
        }
        foreach (['help', 'version'] as $name) {
            if ($own = $command->allOptions()[$name] ?? null) {
                $items[] = $own;
            }
        }
        $this->showHelp('Global options', $items, '', $footer);
        return $this;
    }

    /**
     * A global option's help text: the placeholder first ('<path> Base path ...'), then its environment
     * variable, if any: ' (also: <ENV>=1)' for a switch, ' (also: <ENV>=<placeholder>)' for a value option.
     */
    public function globalOptionDescription(GlobalOption $option): string
    {
        return trim("{$option->placeholder()} {$option->description()} " . $this->environmentNote($option));
    }

    /** How to set a global option from the environment, e.g. '(also: OMEKA_S_CLI_OFFLINE=1)'; '' without one. */
    public function environmentNote(GlobalOption $option): string
    {
        if ($option->env() === null) {
            return '';
        }
        $value = $option->takesValue() ? $option->placeholder() : '1';
        return "(also: {$option->env()}={$value})";
    }

    /** A description with the default help shows for it, as adhocore writes it: 'Level [default: 3]'. */
    public static function withDefault(string $description, mixed $default): string
    {
        if ($default === null || $default === '') {
            return $description;
        }
        return ltrim(sprintf('%s [default: %s]', $description, json_encode($default)));
    }

    /** The legend of a command's help, under its options. */
    public static function legend(): string
    {
        return t('Legend: <required> [optional] variadic...');
    }
}
