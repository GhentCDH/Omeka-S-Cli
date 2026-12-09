<?php

namespace OSC\Cli\Extension;

use Ahc\Cli\Exception as AdhocoreException;
use OSC\Cli\HelpWriter;
use OSC\Cli\PlainOption;
use OSC\Commands\AbstractCommand;
use OSC\Extension\Command;

/**
 * Runs an OSC\Extension\Command as one of our commands: the only place an extension command meets
 * adhocore. It replays the command's definition (the global options are the Application's), and on
 * execute() hands the command its own input, our reporter and output, and the installed Omeka S.
 *
 * Option syntax (the contract's meaning, translated for adhocore, which gets the flags only):
 * - '-f --force' is a switch: true when given, false when not, and never takes the next argument
 *   (a filter returning true; a filter or default the extension gives is not used).
 * - '--level <n>' takes a value when given; left out, it is its default (adhocore would make it mandatory);
 *   given without a value, it is refused when the command runs.
 * - '--level [n]' takes an optional value: true when given without one.
 * - A value option reaches adhocore without its filter and default: the parser takes the next word only
 *   while the value isn't a bool or null, so a filter returning one would leave the value behind.
 *   execute() applies them: the filter to a given value, the default when the option is left out.
 * - An option takes one value: '<n...>' is refused (only an argument can repeat).
 * - An argument with a filter reaches adhocore without its default too (adhocore puts the default in the
 *   value, and the filter could not tell it from a given one; it has no filter for arguments). execute()
 *   applies the filter to a given value (to each value of a repeating argument), or the default.
 */
class ExtensionCommandAdapter extends AbstractCommand
{
    /** @var string[] The extension's argument and option names (camelCase), in declaration order */
    private array $declaredNames = [];

    /** @var array<string, array{flag: string, needsValue: bool, filter: ?callable, default: mixed}> name => value option */
    private array $valueOptions = [];

    /** @var array<string, array{filter: callable, default: mixed, repeats: bool}> name => an argument that has a filter */
    private array $argumentFilters = [];

    /**
     * @throws DefinitionRefused With the reason the definition can't be replayed
     */
    public function __construct(private readonly Command $extension)
    {
        $definition = new ExtensionDefinition();
        $extension->configure($definition);
        $name = $definition->declaredName();
        if ($name === null) {
            throw new DefinitionRefused('it declares no command name');
        }

        try {
            parent::__construct($name, $definition->declaredDescription());
            $this->outputFormats(...$definition->declaredFormats());
        } catch (AdhocoreException $e) {
            throw new DefinitionRefused($e->getMessage(), 0, $e);
        }

        foreach ($definition->declaredParameters() as $parameter) {
            if ($parameter['kind'] === 'argument') {
                $this->replayArgument($parameter['spec'], $parameter['description'], $parameter['filter'], $parameter['default']);
            } else {
                $this->replayOption($parameter['spec'], $parameter['description'], $parameter['filter'], $parameter['default']);
            }
        }

        if ($usages = $definition->declaredUsages()) {
            $this->usage(implode('<eol>', $usages));
        }
    }

    public function execute(): int
    {
        $values = $this->values();
        foreach ($this->valueOptions as $name => $option) {
            $values[$name] = $this->valueOf($option, $values[$name] ?? null);
        }
        foreach ($this->argumentFilters as $name => $argument) {
            $values[$name] = $this->argumentValueOf($argument, $values[$name] ?? null);
        }
        $own = [];
        foreach ($this->declaredNames as $name) {
            $own[$name] = $values[$name] ?? null;
        }

        $context = new ExtensionContext(
            new ExtensionReporter($this->reporter()),
            $this->output(),
            $this->omekaContext(),
            $this->isOffline(),
        );

        return $this->extension->execute(new ExtensionInput($own, $this->declaredNames), $context);
    }

    /**
     * @param array{flag: string, needsValue: bool, filter: ?callable, default: mixed} $option
     * @param string|bool|null $parsed adhocore's value: null left out, true given bare, else the given value
     */
    private function valueOf(array $option, mixed $parsed): mixed
    {
        if ($parsed === null) {
            return $option['default'];
        }
        if ($parsed === true) {
            if ($option['needsValue']) {
                throw new \InvalidArgumentException("Option '{$option['flag']}' needs a value.");
            }
            return true;
        }
        return $option['filter'] ? ($option['filter'])($parsed) : $parsed;
    }

    /**
     * @param array{filter: callable, default: mixed, repeats: bool} $argument
     * @param string|string[]|null $parsed adhocore's value: null (or [] when it repeats) left out, else what was given
     */
    private function argumentValueOf(array $argument, mixed $parsed): mixed
    {
        if ($parsed === null || $parsed === []) {
            // the default, unfiltered; a list for a repeating argument, as adhocore gives an unfiltered one
            $default = $argument['default'] ?? $parsed;
            return $argument['repeats'] ? (array) $default : $default;
        }
        $filter = $argument['filter'];
        return is_array($parsed) ? array_map($filter, $parsed) : $filter($parsed);
    }

    private function replayArgument(string $raw, string $description, ?callable $filter, mixed $default): void
    {
        try {
            $filter === null
                ? $this->argument($raw, $description, $default)
                // without its default (see the class comment); help still shows it
                : $this->argument($raw, HelpWriter::withDefault($description, $default));
        } catch (AdhocoreException $e) {
            throw new DefinitionRefused($e->getMessage(), 0, $e);
        }
        $replayed = $this->allArguments();
        $name = array_key_last($replayed);
        $this->declaredNames[] = $name;
        if ($filter !== null) {
            $this->argumentFilters[$name] = ['filter' => $filter, 'default' => $default, 'repeats' => $replayed[$name]->variadic()];
        }
    }

    private function replayOption(string $raw, string $description, ?callable $filter, mixed $default): void
    {
        // adhocore reads the second word as the long flag, and '<n>' would make the option mandatory:
        // it gets the flags only, and the value rules are ours (see the class comment). The placeholder is
        // the rest of the spec as written: '-l, --limit <0|1>' → flags '-l --limit', placeholder '<0|1>'
        preg_match('/^((?:-[^\s,|<\[]+[\s,|]*)*)(.*)$/s', trim($raw), $parts);
        $flags = trim(preg_replace('/[\s,|]+/', ' ', $parts[1]));
        $placeholder = trim($parts[2]);
        if ($flags === '') {
            throw new DefinitionRefused("option '{$raw}' has no flag");
        }
        $option = new PlainOption($flags);
        if (str_contains($raw, '...')) {
            $repeating = '[' . ltrim($option->long(), '-') . '...]';
            throw new DefinitionRefused("option '{$raw}' takes one value; only an argument can repeat, e.g. '{$repeating}'");
        }
        foreach (array_unique([$option->short(), $option->long()]) as $flag) {
            if (in_array($flag, $this->takenFlags(), true)) {
                throw new DefinitionRefused("option '{$raw}' uses {$flag}, which is already taken");
            }
        }

        $takesValue = str_contains($raw, '<') || str_contains($raw, '[');
        try {
            // help shows no value after the flags: the placeholder leads the description instead
            $this->register($takesValue
                ? (new PlainOption($flags, trim("{$placeholder} {$description}")))->shownDefault($default)
                // the switch is true when given; a bool keeps the parser from taking the next word
                : new PlainOption($flags, $description, false, fn () => true));
        } catch (AdhocoreException $e) {
            throw new DefinitionRefused($e->getMessage(), 0, $e);
        }
        if ($takesValue) {
            $this->valueOptions[$option->attributeName()] = [
                'flag' => $option->long(),
                'needsValue' => str_contains($raw, '<'),
                'filter' => $filter,
                'default' => $default,
            ];
        }
        $this->declaredNames[] = $option->attributeName();
    }

    /**
     * @return string[] The short and long flags this command already registered (a global flag is refused
     *                  by the Application when the command is added to it)
     */
    private function takenFlags(): array
    {
        $flags = [];
        foreach ($this->allOptions() as $registered) {
            $flags[] = $registered->short();
            $flags[] = $registered->long();
        }
        return $flags;
    }
}
