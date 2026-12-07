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
 *   (a filter returning true; a filter or default the extension gives is not used).
 * - '--level <n>' takes a value when given; left out, it is its default (adhocore would make it mandatory);
 *   given without a value, it is refused when the command runs.
 * - '--level [n]' takes an optional value: true when given without one.
 * - A value option reaches adhocore without its filter and default: the parser takes the next word only
 *   while the value isn't a bool or null, so a filter returning one would leave the value behind.
 *   execute() applies them: the filter to a given value, the default when the option is left out.
 * - An option takes one value: '<n...>' is refused (only an argument can repeat).
 */
class ExtensionCommandAdapter extends AbstractCommand
{
    /** Flags an extension option may not use besides the registered ones. */
    private const RESERVED_FLAGS = ['--debug', '--skip-extensions'];

    /** @var string[] The extension's argument and option names (camelCase), in declaration order */
    private array $declaredNames = [];

    /** @var array<string, array{flag: string, needsValue: bool, filter: ?callable, default: mixed}> name => value option */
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
        } catch (AdhocoreException $e) {
            throw new \InvalidArgumentException("{$class}: {$e->getMessage()}", 0, $e);
        }

        foreach ($definition->declaredParameters() as $parameter) {
            if ($parameter['kind'] === 'argument') {
                $this->replayArgument($parameter['spec'], $parameter['description'], $parameter['default']);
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

    private function replayArgument(string $raw, string $description, mixed $default): void
    {
        try {
            $this->argument($raw, $description, $default);
        } catch (AdhocoreException $e) {
            $class = $this->extension::class;
            throw new \InvalidArgumentException("{$class}: {$e->getMessage()}", 0, $e);
        }
        $this->declaredNames[] = array_key_last($this->allArguments());
    }

    private function replayOption(string $raw, string $description, ?callable $filter, mixed $default): void
    {
        $class = $this->extension::class;
        // adhocore reads the second word as the long flag, and '<n>' would make the option mandatory:
        // it gets the flags only, and the value rules are ours (see the class comment)
        $words = preg_split('/[\s,|]+/', trim($raw));
        $flags = implode(' ', array_filter($words, fn ($word) => str_starts_with($word, '-')));
        if ($flags === '') {
            throw new \InvalidArgumentException("{$class}: option '{$raw}' has no flag.");
        }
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
            // help shows no value after the flags: the placeholder leads the description instead
            $placeholder = implode(' ', array_filter($words, fn ($word) => !str_starts_with($word, '-')));
            $this->register($takesValue
                ? (new ExtensionOption($flags, trim("{$placeholder} {$description}")))->shownDefault($default)
                // the switch is true when given; a bool keeps the parser from taking the next word
                : new ExtensionOption($flags, $description, false, fn () => true));
        } catch (AdhocoreException $e) {
            throw new \InvalidArgumentException("{$class}: {$e->getMessage()}", 0, $e);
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
