<?php

namespace OSC\Cli\Extension;

use OSC\Cli\GlobalOptions;
use OSC\Exceptions\OmekaDatabaseUnreachableException;
use OSC\Exceptions\OmekaNotInstalledException;
use OSC\Extension\Command;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;
use OSC\Extension\Omeka;
use OSC\Extension\Output;
use OSC\Extension\OutputFormat;
use OSC\Extension\Reporter;
use OSC\Extension\Verbosity;
use OSC\Omeka\ModuleApi;
use OSC\Omeka\OmekaContext;

/**
 * Loads the extension commands of an Omeka S: starts it, reads its active modules' omeka_s_cli config
 * and hands it to the discovery. Loading never throws: a failure is a result too (DiscoveredExtensions::failed()),
 * which explains a "command not found", so built-in commands keep working whatever state the Omeka S is in.
 */
final class ExtensionLoader
{
    /** Where a module declares its extension commands, in its own config. */
    private const CONFIG_KEY = 'omeka_s_cli';

    /** The environment variable that turns extension commands off, like --skip-extensions. */
    public const SKIP_ENV = 'OMEKA_S_CLI_SKIP_EXTENSIONS';

    /** Every type of the extension contracts, loaded from omeka-s-cli before any module's autoloader exists. */
    public const CONTRACT_TYPES = [
        Command::class,
        Context::class,
        Definition::class,
        Input::class,
        Omeka::class,
        Output::class,
        OutputFormat::class,
        Reporter::class,
        Verbosity::class,
    ];

    public function __construct(private readonly OmekaContext $context, private readonly ExtensionDiscovery $discovery)
    {
    }

    /**
     * @param string[] $builtInNames The names of the commands already registered
     * @param GlobalOptions $globalOptions The options every command shares, whose flags a command may not declare
     */
    public function load(array $builtInNames, GlobalOptions $globalOptions): DiscoveredExtensions
    {
        try {
            return $this->discovery->discover($this->moduleConfigs(), $builtInNames, $globalOptions);
        } catch (\Throwable $e) {
            return DiscoveredExtensions::failed($e);
        }
    }

    /**
     * @return array<string, mixed> Active module name => its omeka_s_cli config, null when it has none
     * @throws ExtensionsUnavailable When no Omeka S is found
     * @throws OmekaNotInstalledException When it is not installed
     * @throws OmekaDatabaseUnreachableException When its database can't be reached
     * @throws \Exception When the base path is invalid or Omeka S fails to start
     */
    private function moduleConfigs(): array
    {
        if (!$this->context->isAvailable()) {
            throw new ExtensionsUnavailable('no Omeka S installation found (run omeka-s-cli inside one, or pass --base-path)');
        }
        $this->loadContractTypes();
        $instance = $this->context->bootstrappedInstance();
        $instance->assertInstalled();

        return (new ModuleApi($instance))->moduleConfigs(self::CONFIG_KEY);
    }

    /**
     * Load the contract types from omeka-s-cli itself: a module that wrongly bundles the package in its own
     * vendor/ (its autoloader is prepended when Omeka S starts) can't swap in another version.
     */
    private function loadContractTypes(): void
    {
        foreach (self::CONTRACT_TYPES as $type) {
            interface_exists($type) || enum_exists($type);
        }
    }
}
