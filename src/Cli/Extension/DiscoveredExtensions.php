<?php

namespace OSC\Cli\Extension;

/**
 * What loading the extension commands gave: the commands to add, the warnings for what was left out, and
 * why a name the user may type is not there. A failed load (no Omeka S, not installed, it can't start) is
 * one too, without commands, which keeps its failure to explain a "command not found".
 */
final readonly class DiscoveredExtensions
{
    /**
     * @param ExtensionCommandAdapter[] $commands
     * @param string[] $warnings One line per command or module left out
     * @param array<string, string> $reasons Command name => why it is left out
     * @param string[] $moduleReasons Warnings for modules whose commands are left out without a known name
     * @param \Throwable|null $failure Why loading failed; null when it did not
     */
    public function __construct(
        private array $commands,
        private array $warnings,
        private array $reasons,
        private array $moduleReasons,
        private ?\Throwable $failure = null,
    ) {
    }

    /** A load that failed: nothing found, $failure explains every missing name. */
    public static function failed(\Throwable $failure): self
    {
        return new self([], [], [], [], $failure);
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

    public function failure(): ?\Throwable
    {
        return $this->failure;
    }

    /**
     * Why $name may be missing, for a "command not found": why loading failed; else why a command by that
     * name is left out; else the warnings for modules left out before their commands' names were known,
     * since one of them may be the command typed.
     *
     * @return string[]
     */
    public function notFoundReasons(string $name): array
    {
        if ($this->failure !== null) {
            return ["Extension commands could not be loaded: {$this->failure->getMessage()}"];
        }
        return isset($this->reasons[$name]) ? [$this->reasons[$name]] : $this->moduleReasons;
    }
}
