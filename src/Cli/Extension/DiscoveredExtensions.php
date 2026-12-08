<?php

namespace OSC\Cli\Extension;

/**
 * What ExtensionDiscovery found: the extension commands to add, the warnings for what it left out, and
 * why a name the user may type is not there.
 */
final readonly class DiscoveredExtensions
{
    /**
     * @param ExtensionCommandAdapter[] $commands
     * @param string[] $warnings One line per command or module left out
     * @param array<string, string> $reasons Command name => why it is left out
     * @param string[] $moduleReasons Warnings for modules whose commands are left out without a known name
     */
    public function __construct(
        private array $commands,
        private array $warnings,
        private array $reasons,
        private array $moduleReasons,
    ) {
    }

    /** @return ExtensionCommandAdapter[] */
    public function commands(): array
    {
        return $this->commands;
    }

    /** @return string[] */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** Why the extension command $name is left out, or null when no module left out a command by that name. */
    public function reasonFor(string $name): ?string
    {
        return $this->reasons[$name] ?? null;
    }

    /**
     * The warnings for modules whose commands are left out before their names were known: one of them
     * may be the command the user typed.
     *
     * @return string[]
     */
    public function moduleReasons(): array
    {
        return $this->moduleReasons;
    }
}
