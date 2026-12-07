<?php

namespace OSC\Cli\Extension;

use Ahc\Cli\Exception as AdhocoreException;
use OSC\Commands\AbstractCommand;
use OSC\Extension\Command;

/**
 * Runs an OSC\Extension\Command as one of our commands: the only place an extension command meets
 * adhocore. It replays the command's definition (with the global options), and on execute() hands the
 * command its own input, our reporter and output, and the installed Omeka S.
 *
 * Option syntax (the contract's meaning, translated for adhocore, which gets the flags only):
 * - '-f --force' is a switch: true when given, false when not, and never takes the next argument
 *   (a bool filter; a filter or default the extension gives is not used).
 * - '--level <n>' takes a value when given; left out, it is its default (adhocore would make it mandatory);
 *   given without a value, it is refused when the command runs.
 * - '--level [n]' takes an optional value: true when given without one.
 * - An option takes one value: '<n...>' is refused (only an argument can repeat).
 */
class ExtensionCommandAdapter extends AbstractCommand
{
    /** Flags an extension option may not use besides the registered ones. */
    private const RESERVED_FLAGS = ['--debug'];

    /** @var string[] The extension's argument and option names (camelCase), in declaration order */
    private array $declaredNames = [];

    /** @var array<string, string> name => long flag, for the '<n>' options */
    private array $valueOptions = [];

    public function __construct(private readonly Command $extension)
    {
        $class = $extension::class;
        $definition = new ExtensionDefinition();
        $extension->configure($definition);
        $name = $definition->declaredName();
        if ($name === null) {
            throw new \InvalidArgumentException("{$class} declares no command name.");
        }

        try {
            parent::__construct($name, $definition->declaredDescription());
            $this->outputFormats(...$definition->declaredFormats());
            foreach ($definition->declaredArguments() as [$raw, $description, $default]) {
                $this->argument($raw, $description, $default);
                $this->declaredNames[] = array_key_last($this->allArguments());
            }
        } catch (AdhocoreException $e) {
            throw new \InvalidArgumentException("{$class}: {$e->getMessage()}", 0, $e);
        }

        foreach ($definition->declaredOptions() as [$raw, $description, $filter, $default]) {
            $this->replayOption($raw, $description, $filter, $default);
        }

        if ($usages = $definition->declaredUsages()) {
            $this->usage(implode('<eol>', $usages));
        }
    }

    public function execute(): int
    {
        $values = $this->values();
        foreach ($this->valueOptions as $name => $flag) {
            if (($values[$name] ?? null) === true) {
                throw new \InvalidArgumentException("Option '{$flag}' needs a value.");
            }
        }
        $own = [];
        foreach ($this->declaredNames as $name) {
            $own[$name] = $values[$name] ?? null;
        }

        $context = new ExtensionContext(
            new ExtensionReporter($this->reporter()),
            $this->output(),
            fn () => $this->getOmekaInstance()
        );

        return $this->extension->execute(new ExtensionInput($own, $this->declaredNames), $context);
    }

    private function replayOption(string $raw, string $description, ?callable $filter, mixed $default): void
    {
        $class = $this->extension::class;
        // adhocore reads the second word as the long flag, and '<n>' would make the option mandatory:
        // it gets the flags only, and the value rules are ours (see the class comment)
        $flags = implode(' ', array_filter(preg_split('/[\s,|]+/', trim($raw)), fn ($word) => str_starts_with($word, '-')));
        $option = new ExtensionOption($flags);
        if (str_contains($raw, '...')) {
            $repeating = '[' . ltrim($option->long(), '-') . '...]';
            throw new \InvalidArgumentException("{$class}: option '{$raw}' takes one value; only an argument can repeat, e.g. '{$repeating}'.");
        }
        foreach (array_unique([$option->short(), $option->long()]) as $flag) {
            if (in_array($flag, $this->takenFlags(), true)) {
                throw new \InvalidArgumentException("{$class}: option '{$raw}' uses {$flag}, which is already taken.");
            }
        }

        $takesValue = str_contains($raw, '<') || str_contains($raw, '[');
        try {
            $this->register($takesValue
                ? new ExtensionOption($flags, $description, $default, $filter)
                : new ExtensionOption($flags, $description, false, 'boolval'));
        } catch (AdhocoreException $e) {
            throw new \InvalidArgumentException("{$class}: {$e->getMessage()}", 0, $e);
        }
        if (str_contains($raw, '<')) {
            $this->valueOptions[$option->attributeName()] = $option->long();
        }
        $this->declaredNames[] = $option->attributeName();
    }

    /** @return string[] The short and long flags already registered, plus the reserved ones. */
    private function takenFlags(): array
    {
        $flags = self::RESERVED_FLAGS;
        foreach ($this->allOptions() as $registered) {
            $flags[] = $registered->short();
            $flags[] = $registered->long();
        }
        return $flags;
    }
}
