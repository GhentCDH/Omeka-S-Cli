<?php

namespace OSC\Cli\Extension;

use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use OSC\Extension\Command;

/**
 * Turns the extension commands that modules declare into commands to add, and warns about each one it
 * leaves out instead of failing: one bad declaration never breaks anything else.
 *
 * A module declares them in its own config (its module.config.php), read per module so each module's
 * api constraint applies to its own commands only:
 *     'omeka_s_cli' => ['api' => '^0.1', 'commands' => [\MyModule\Cli\ListCommand::class]]
 *
 * A command is left out when its class can't be loaded or created, its definition is refused, its name
 * is not prefix:name, its prefix is one of omeka-s-cli's own, an earlier module took its name, or it
 * declares a global option's flag. A module's commands are all left out when its api constraint does
 * not allow the bundled contracts' version. Never overrides.
 */
final class ExtensionDiscovery
{
    /**
     * @param string|null $apiVersion The bundled omeka-s-contrib/omeka-s-cli-extension version ('0.1.0'), null when unknown
     */
    public function __construct(private readonly ?string $apiVersion)
    {
    }

    /**
     * @param array<string, array|null> $modules Module name => its omeka_s_cli config, in load order
     * @param string[] $builtInNames The names of the commands already registered
     * @param string[] $globalFlags The Application's global option flags
     */
    public function discover(array $modules, array $builtInNames, array $globalFlags): DiscoveredExtensions
    {
        $builtInPrefixes = [];
        foreach ($builtInNames as $builtInName) {
            if (str_contains($builtInName, ':')) {
                $builtInPrefixes[strstr($builtInName, ':', true)] = true;
            }
        }

        $commands = [];
        $owners = [];
        $warnings = [];
        $reasons = [];
        $moduleReasons = [];
        $leaveOutName = function (string $name, string $module, string $reason) use (&$reasons, &$commands): void {
            if (!isset($commands[$name]) && !isset($reasons[$name])) {
                $reasons[$name] = "{$name} is provided by module {$module}, but is left out: {$reason}";
            }
        };

        foreach ($modules as $module => $config) {
            if (!is_array($config) || !isset($config['commands'])) {
                continue;
            }
            $classes = $config['commands'];
            if (!is_array($classes) || !array_is_list($classes) || array_filter($classes, fn ($class) => !is_string($class))) {
                $warning = "Module {$module}: its extension commands are left out: omeka_s_cli.commands is not a list of class names";
                $warnings[] = $warning;
                $moduleReasons[] = $warning;
                continue;
            }

            if (array_key_exists('api', $config) && ($reason = $this->apiMismatch($config['api'])) !== null) {
                $warning = "Module {$module}: its extension commands are left out: {$reason}";
                $warnings[] = $warning;
                $learnedNames = array_filter(array_map(fn (string $class) => $this->declaredNameOf($class), $classes));
                foreach ($learnedNames as $name) {
                    $leaveOutName($name, $module, $reason);
                }
                if (!$learnedNames) {
                    $moduleReasons[] = $warning;
                }
                continue;
            }

            foreach ($classes as $class) {
                try {
                    $command = $this->adapt($class);
                } catch (\InvalidArgumentException $e) {
                    $warnings[] = "Module {$module}: {$class} is left out: {$e->getMessage()}";
                    continue;
                }

                $name = $command->name();
                $reason = $this->nameProblem($name, $builtInPrefixes, $owners)
                    ?? $this->flagProblem($command, $globalFlags);
                if ($reason !== null) {
                    $warnings[] = "Module {$module}: {$class} is left out: {$reason}";
                    $leaveOutName($name, $module, $reason);
                    continue;
                }
                $commands[$name] = $command;
                $owners[$name] = $module;
                unset($reasons[$name]);
            }
        }

        return new DiscoveredExtensions(array_values($commands), $warnings, $reasons, $moduleReasons);
    }

    /** Why the module's api constraint keeps its commands out, or null when it allows this version. */
    private function apiMismatch(mixed $constraint): ?string
    {
        $constraintText = is_string($constraint) ? $constraint : json_encode($constraint);
        $invalid = "its api constraint '{$constraintText}' is not a valid version constraint";
        if (!is_string($constraint)) {
            return $invalid;
        }
        try {
            (new VersionParser())->parseConstraints($constraint);
            if ($this->apiVersion !== null && Semver::satisfies($this->apiVersion, $constraint)) {
                return null;
            }
        } catch (\Throwable) {
            return $invalid;
        }
        return "it needs extension API {$constraint}; this omeka-s-cli provides " . ($this->apiVersion ?? 'an unknown version');
    }

    /** The name a class declares, without adapting it; null when that fails in any way. */
    private function declaredNameOf(string $class): ?string
    {
        try {
            if (!class_exists($class) || !is_subclass_of($class, Command::class)) {
                return null;
            }
            $definition = new ExtensionDefinition();
            (new $class())->configure($definition);
            return $definition->declaredName();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @throws \InvalidArgumentException With the reason the class is left out */
    private function adapt(string $class): ExtensionCommandAdapter
    {
        try {
            $isLoaded = class_exists($class);
        } catch (\Throwable $e) {
            // the autoloader found the file, but it doesn't load (a syntax error, a missing parent class)
            throw new \InvalidArgumentException("it could not be loaded: {$e->getMessage()}", 0, $e);
        }
        if (!$isLoaded) {
            throw new \InvalidArgumentException('the class does not exist');
        }
        if (!is_subclass_of($class, Command::class)) {
            throw new \InvalidArgumentException('it does not implement ' . Command::class);
        }

        try {
            $extension = new $class();
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException("it could not be created: {$e->getMessage()}", 0, $e);
        }

        try {
            return new ExtensionCommandAdapter($extension);
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            foreach (["{$class}: ", "{$class} "] as $classPrefix) {
                if (str_starts_with($message, $classPrefix)) {
                    $message = substr($message, strlen($classPrefix));
                    break;
                }
            }
            throw new \InvalidArgumentException($message, 0, $e);
        }
    }

    /**
     * @param array<string, true> $builtInPrefixes
     * @param array<string, string> $owners Name => the module that provides it
     */
    private function nameProblem(string $name, array $builtInPrefixes, array $owners): ?string
    {
        if (!str_contains($name, ':')) {
            return "its name '{$name}' is not prefix:name";
        }
        $prefix = strstr($name, ':', true);
        if (isset($builtInPrefixes[$prefix])) {
            return "its prefix '{$prefix}:' belongs to omeka-s-cli's own commands";
        }
        if (isset($owners[$name])) {
            return "{$name} is already provided by module {$owners[$name]}";
        }
        return null;
    }

    /** @param string[] $globalFlags */
    private function flagProblem(ExtensionCommandAdapter $command, array $globalFlags): ?string
    {
        foreach ($command->allOptions() as $option) {
            if (in_array($option->long(), ['--help', '--version'], true)) {
                continue;
            }
            foreach ([$option->short(), $option->long()] as $flag) {
                if (in_array($flag, $globalFlags, true)) {
                    return "it declares {$flag}, a global option";
                }
            }
        }
        return null;
    }
}
