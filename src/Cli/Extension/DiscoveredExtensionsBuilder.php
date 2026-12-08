<?php

namespace OSC\Cli\Extension;

/**
 * Collects what ExtensionDiscovery finds, module by module: the commands it adds, and the warnings and
 * not-found reasons for what it leaves out.
 *
 * @internal Used by ExtensionDiscovery only
 */
final class DiscoveredExtensionsBuilder
{
    /** @var array<string, ExtensionCommandAdapter> name => command */
    private array $commands = [];

    /** @var array<string, string> name => the module that provides it */
    private array $owners = [];

    /** @var string[] */
    private array $warnings = [];

    /** @var array<string, string> name => why the command by that name is left out */
    private array $reasons = [];

    /** @var string[] The warnings for modules left out before their commands' names were known */
    private array $moduleReasons = [];

    public function add(string $module, ExtensionCommandAdapter $command): void
    {
        $name = $command->name();
        $this->commands[$name] = $command;
        $this->owners[$name] = $module;
        // an earlier module's left-out command by this name needs no explaining: the name is there
        unset($this->reasons[$name]);
    }

    /**
     * @param string|null $name The name the class declares, when it is known
     */
    public function leaveOut(string $module, string $class, string $reason, ?string $name = null): void
    {
        $this->warnings[] = "Module {$module}: {$class} is left out: {$reason}";
        if ($name !== null) {
            $this->explain($name, $module, $reason);
        }
    }

    /**
     * @param string[] $names The names its commands declare, as far as they could be learned
     */
    public function leaveOutModule(string $module, string $reason, array $names = []): void
    {
        $warning = "Module {$module}: its extension commands are left out: {$reason}";
        $this->warnings[] = $warning;
        foreach ($names as $name) {
            $this->explain($name, $module, $reason);
        }
        if (!$names) {
            $this->moduleReasons[] = $warning;
        }
    }

    /** @return array<string, string> The commands added so far: name => the module that provides it */
    public function owners(): array
    {
        return $this->owners;
    }

    public function build(): DiscoveredExtensions
    {
        return new DiscoveredExtensions(array_values($this->commands), $this->warnings, $this->reasons, $this->moduleReasons);
    }

    /** Keep why $name is left out, unless a module provides it or an earlier reason was kept. */
    private function explain(string $name, string $module, string $reason): void
    {
        if (!isset($this->commands[$name]) && !isset($this->reasons[$name])) {
            $this->reasons[$name] = "{$name} is provided by module {$module}, but is left out: {$reason}";
        }
    }
}
