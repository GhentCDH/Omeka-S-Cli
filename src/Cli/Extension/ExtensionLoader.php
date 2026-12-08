<?php

namespace OSC\Cli\Extension;

use OSC\Omeka\ModuleApi;
use OSC\Omeka\OmekaContext;
use OSC\Omeka\OmekaInstance;

/**
 * Loads the extension commands of an Omeka S: starts it, reads its active modules' omeka_s_cli config
 * and hands it to the discovery. Loading never throws: a failure is kept to explain a "command not found",
 * so built-in commands keep working whatever state the Omeka S is in.
 */
final class ExtensionLoader
{
    /** Where a module declares its extension commands, in its own config. */
    private const CONFIG_KEY = 'omeka_s_cli';

    /** Seconds a database connection may take while starting Omeka S (PHP's default is 60). */
    private const CONNECT_TIMEOUT = 5;

    /** The extension contract types, loaded from omeka-s-cli before any module's autoloader exists. */
    private const CONTRACT_INTERFACES = [
        \OSC\Extension\Command::class,
        \OSC\Extension\Definition::class,
        \OSC\Extension\Input::class,
        \OSC\Extension\Context::class,
        \OSC\Extension\Reporter::class,
        \OSC\Extension\Output::class,
        \OSC\Extension\Omeka::class,
    ];

    private ?DiscoveredExtensions $found = null;

    /** Why loading failed; null when it did not. */
    private ?string $failure = null;

    public function __construct(private readonly OmekaContext $context, private readonly ExtensionDiscovery $discovery)
    {
    }

    /**
     * @param string[] $builtInNames The names of the commands already registered
     * @param string[] $globalFlags The Application's global option flags
     * @return DiscoveredExtensions|null What was found; null when loading failed (see notFoundReasons())
     */
    public function load(array $builtInNames, array $globalFlags): ?DiscoveredExtensions
    {
        try {
            $this->found = $this->discovery->discover($this->moduleConfigs(), $builtInNames, $globalFlags);
        } catch (\Throwable $e) {
            $this->failure = $e->getMessage();
        }
        return $this->found;
    }

    /**
     * Why $name may be missing, for a "command not found": the reason an extension command by that name
     * is left out, else the modules left out before their names were known, else why loading failed.
     *
     * @return string[]
     */
    public function notFoundReasons(string $name): array
    {
        if ($this->found !== null) {
            $reason = $this->found->reasonFor($name);
            return $reason !== null ? [$reason] : $this->found->moduleReasons();
        }
        if ($this->failure !== null) {
            return ["Extension commands could not be loaded: {$this->failure}"];
        }
        return [];
    }

    /**
     * @return array<string, mixed> Active module name => its omeka_s_cli config, null when it has none
     * @throws ExtensionsUnavailable When no Omeka S is found, or it is not installed
     * @throws \Exception When the base path is invalid or Omeka S fails to start
     */
    private function moduleConfigs(): array
    {
        if (!$this->context->isAvailable()) {
            throw new ExtensionsUnavailable('no Omeka S installation found (run omeka-s-cli inside one, or pass --base-path)');
        }
        $this->loadContractTypes();
        $instance = $this->withConnectTimeout(function (): OmekaInstance {
            $instance = $this->context->bootstrappedInstance();
            if (!$instance->getStatus()->isInstalled()) {
                throw new ExtensionsUnavailable('Omeka S is not installed');
            }
            return $instance;
        });

        return (new ModuleApi($instance))->moduleConfigs(self::CONFIG_KEY);
    }

    /**
     * Load the contract types from omeka-s-cli itself: a module that wrongly bundles the package in its own
     * vendor/ (its autoloader is prepended when Omeka S starts) can't swap in another version.
     */
    private function loadContractTypes(): void
    {
        foreach (self::CONTRACT_INTERFACES as $interface) {
            interface_exists($interface);
        }
        enum_exists(\OSC\Extension\OutputFormat::class);
    }

    /**
     * Run $start with a short database connect timeout: an unreachable database would otherwise hold the
     * command list or a typo for a minute (default_socket_timeout).
     */
    private function withConnectTimeout(\Closure $start): OmekaInstance
    {
        $previous = ini_get('default_socket_timeout');
        ini_set('default_socket_timeout', (string) self::CONNECT_TIMEOUT);
        try {
            return $start();
        } finally {
            ini_set('default_socket_timeout', $previous);
        }
    }
}
