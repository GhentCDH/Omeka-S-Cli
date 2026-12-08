<?php

namespace OSC\Cli\Extension;

use Composer\InstalledVersions;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use OSC\Cli\GlobalOptions;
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
 * fails assertExtensionName() (an earlier module took it, among others), or it declares a global option's
 * flag. A module's commands are all left out when its config is not a list of class names, or its api
 * constraint does not allow the bundled contracts' version. Never overrides.
 */
final class ExtensionDiscovery
{
    /** The package of the extension contracts, whose version a module's api constraint is checked against. */
    public const API_PACKAGE = 'omeka-s-contrib/omeka-s-cli-extension';

    /**
     * An extension command's name: two words joined by exactly one ':', each a lowercase letter followed by
     * lowercase letters and digits, in parts joined by single hyphens (code-snippet:list, disk-quota:set),
     * the form of omeka-s-cli's own commands. Never starts with '-', which the command line takes for an option.
     */
    private const NAME_PATTERN = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*:[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/';

    /**
     * @param string|null $apiVersion The bundled omeka-s-contrib/omeka-s-cli-extension version ('0.1.0'), null when unknown
     */
    public function __construct(private readonly ?string $apiVersion)
    {
    }

    /**
     * Check that $name can be an extension command's: prefix:name like omeka-s-cli's own commands (see
     * NAME_PATTERN), with a prefix none of them uses, and not taken by another module.
     *
     * @param string[] $builtInNames The names of the commands already registered
     * @param array<string, string> $owners The extension commands found so far: name => the module that provides it
     * @throws \InvalidArgumentException With the reason it can't
     */
    public static function assertExtensionName(string $name, array $builtInNames, array $owners = []): void
    {
        if (!preg_match(self::NAME_PATTERN, $name)) {
            throw new \InvalidArgumentException(
                "its name '{$name}' is not prefix:name in lowercase letters, digits and single hyphens (e.g. code-snippet:list)"
            );
        }
        $prefix = strstr($name, ':', true);
        foreach ($builtInNames as $builtInName) {
            if (str_starts_with($builtInName, "{$prefix}:")) {
                throw new \InvalidArgumentException("its prefix '{$prefix}:' belongs to omeka-s-cli's own commands");
            }
        }
        if (isset($owners[$name])) {
            throw new \InvalidArgumentException("{$name} is already provided by module {$owners[$name]}");
        }
    }

    /** A discovery that checks api constraints against the installed contracts package (version unknown: null). */
    public static function withInstalledApiVersion(): self
    {
        try {
            $version = InstalledVersions::getPrettyVersion(self::API_PACKAGE);
        } catch (\OutOfBoundsException) {
            $version = null;
        }
        return new self($version === null ? null : ltrim($version, 'v'));
    }

    /**
     * @param array<string, mixed> $modules Module name => its omeka_s_cli config (null: none), in load order
     * @param string[] $builtInNames The names of the commands already registered
     * @param GlobalOptions $globalOptions The options every command shares, whose flags a command may not declare
     */
    public function discover(array $modules, array $builtInNames, GlobalOptions $globalOptions): DiscoveredExtensions
    {
        $found = new DiscoveredExtensionsBuilder();
        foreach ($modules as $module => $config) {
            if ($config === null) {
                continue;
            }
            try {
                $classes = $this->declaredClasses($config);
            } catch (\InvalidArgumentException $e) {
                $found->leaveOutModule($module, $e->getMessage());
                continue;
            }
            if ($classes && array_key_exists('api', $config)) {
                try {
                    $this->assertApiSatisfied($config['api']);
                } catch (\InvalidArgumentException $e) {
                    $found->leaveOutModule($module, $e->getMessage(), $this->declaredNames($classes));
                    continue;
                }
            }

            foreach ($classes as $class) {
                try {
                    $command = $this->adapt($class);
                } catch (\InvalidArgumentException $e) {
                    $found->leaveOut($module, $class, $e->getMessage());
                    continue;
                }
                try {
                    self::assertExtensionName($command->name(), $builtInNames, $found->owners());
                    $globalOptions->assertFlagsFree($command);
                } catch (\InvalidArgumentException $e) {
                    $found->leaveOut($module, $class, $e->getMessage(), $command->name());
                    continue;
                }
                $found->add($module, $command);
            }
        }

        return $found->build();
    }

    /**
     * @return string[] The command classes a module's config declares ([] when it declares none)
     * @throws \InvalidArgumentException When the config is not an array, or its commands not a list of class names
     */
    private function declaredClasses(mixed $config): array
    {
        if (!is_array($config)) {
            throw new \InvalidArgumentException('omeka_s_cli is not an array');
        }
        $classes = $config['commands'] ?? [];
        if (!is_array($classes) || !array_is_list($classes) || array_filter($classes, fn ($class) => !is_string($class))) {
            throw new \InvalidArgumentException('omeka_s_cli.commands is not a list of class names');
        }
        return $classes;
    }

    /** @throws \InvalidArgumentException When the module's api constraint does not allow this omeka-s-cli */
    private function assertApiSatisfied(mixed $constraint): void
    {
        if (!is_string($constraint) || !$this->isValidConstraint($constraint)) {
            $constraintText = is_string($constraint) ? $constraint : json_encode($constraint);
            throw new \InvalidArgumentException("its api constraint '{$constraintText}' is not a valid version constraint");
        }
        if ($this->apiVersion === null || !Semver::satisfies($this->apiVersion, $constraint)) {
            $providedVersion = $this->apiVersion ?? 'an unknown version';
            throw new \InvalidArgumentException("it needs extension API {$constraint}; this omeka-s-cli provides {$providedVersion}");
        }
    }

    private function isValidConstraint(string $constraint): bool
    {
        try {
            (new VersionParser())->parseConstraints($constraint);
            return true;
        } catch (\UnexpectedValueException) {
            return false;
        }
    }

    /**
     * @param string[] $classes
     * @return string[] The names the classes declare, leaving out each class that can't tell
     */
    private function declaredNames(array $classes): array
    {
        return array_values(array_filter(array_map(fn (string $class) => $this->declaredNameOf($class), $classes)));
    }

    /** The name a class declares, without adapting it; null when that fails in any way. */
    private function declaredNameOf(string $class): ?string
    {
        try {
            $definition = new ExtensionDefinition();
            $this->instantiate($class)->configure($definition);
            return $definition->declaredName();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @throws \InvalidArgumentException With the reason the class is left out */
    private function adapt(string $class): ExtensionCommandAdapter
    {
        $extension = $this->instantiate($class);
        try {
            return new ExtensionCommandAdapter($extension);
        } catch (DefinitionRefused $e) {
            throw $e;
        } catch (\Throwable $e) {
            // the module's own configure() failed
            throw new \InvalidArgumentException("its configure() failed: {$e->getMessage()}", 0, $e);
        }
    }

    /** @throws \InvalidArgumentException With the reason the class can't be used */
    private function instantiate(string $class): Command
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
            return new $class();
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException("it could not be created: {$e->getMessage()}", 0, $e);
        }
    }
}
