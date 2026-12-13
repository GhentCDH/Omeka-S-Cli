<?php
namespace OSC\Blueprint;

use Exception;
use InvalidArgumentException;
use OSC\Cli\Reporter;
use OSC\Commands\AbstractCommand;
use OSC\Helper\Config\DatabaseConfig;
use OSC\Helper\Config\UserConfig;
use OSC\Helper\Offline;

/**
 * The deploy "core" phase: download the Omeka S core (if absent), write database.ini (when it configures
 * no database), and install the core, unless Omeka S is installed already (the deprecated --force reset
 * empties its database first, through db:clear).
 *
 * No database access of its own: whether Omeka S is installed is core:status --is-installed's answer, in a
 * child process; the reset is db:clear; the install runs core:install in-process, on the empty database.
 * A helper for {@see \OSC\Commands\Blueprint\DeployCommand}; it drives the existing commands through the
 * invoking command.
 */
class CoreInstaller
{
    /**
     * @param AbstractCommand $command  The invoking command (for command lookup and the Omeka S path)
     * @param Reporter        $reporter The invoking command's messages; sub-commands run at its verbosity
     */
    public function __construct(private AbstractCommand $command, private Reporter $reporter)
    {
    }

    /**
     * Ensure the core is downloaded, configured and installed at $targetPath.
     *
     * @param array<string, ?string> $databaseOptions The deploy's --db-* options ('host', 'port', 'dbname',
     *                                                'username', 'password'; null when not given), used
     *                                                only when database.ini configures no database
     */
    public function run(Blueprint $blueprint, string $targetPath, array $databaseOptions, UserConfig $admin, bool $force): void
    {
        $this->reporter->section('Core');

        // the credentials first: missing --db-* options are refused before the core is downloaded
        $database = null;
        if (!DatabaseConfig::isConfiguredAt($targetPath)) {
            $database = $this->databaseFromOptions($targetPath, $databaseOptions);
        } elseif (array_filter($databaseOptions, fn ($value) => $value !== null && $value !== '')) {
            $this->reporter->note('config/database.ini already configures a database: the --db-* options are not used.');
        }

        // 1. core files
        $this->download($blueprint, $targetPath);

        // 2. database.ini. Omeka's core zip ships an empty template, so "the file exists" is not
        //    enough: write our credentials whenever the file configures no database (fresh install), and
        //    keep it when it does (a reset reuses it; another driver's settings are left alone).
        if (!DatabaseConfig::isConfiguredAt($targetPath)) {
            $this->reporter->note('Writing database.ini ...');
            ($database ?? $this->databaseFromOptions($targetPath, $databaseOptions))->writeIniFile($targetPath . '/config/database.ini');
        }

        // 3. an installed Omeka S is refused; the deprecated --force empties its database first
        if ($this->isInstalled($targetPath, ['basePath' => $targetPath])) {
            if (!$force) {
                throw new Exception(
                    "Omeka S is already installed at {$targetPath}. Use --skip core to deploy onto it, "
                    . "or empty its database with 'omeka-s-cli db:clear --force' to install it again."
                );
            }
            $this->reporter->warning(
                "Resetting an installed Omeka S with --force is deprecated and will be removed in 2.0: "
                . "run 'omeka-s-cli db:clear --force' first."
            );
            $this->runSubcommand('db:clear', fn ($c) => $c->execute(true));
        }

        // 4. install the core (in-process, empty database)
        $install = $blueprint->install();
        $this->reporter->note('Installing Omeka S core ...');
        $this->runSubcommand('core:install', function ($c) use ($install, $admin) {
            $c->execute(
                (string) ($install['title'] ?? 'Omeka S'),
                (string) ($install['timezone'] ?? 'UTC'),
                (string) ($install['locale'] ?? 'en_US'),
                $admin->getEmail(),
                $admin->getName(),
                $admin->getPassword(),
            );
        });
    }

    /**
     * The database for a database.ini that configures none: the deploy's --db-* options over what the file
     * holds (Omeka's template holds nothing).
     *
     * @param array<string, ?string> $databaseOptions
     *
     * @throws InvalidArgumentException When options are missing, naming the deploy's options
     */
    private function databaseFromOptions(string $targetPath, array $databaseOptions): DatabaseConfig
    {
        try {
            return DatabaseConfig::fromOmekaPath($targetPath, $databaseOptions);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException(
                $e->getMessage() . ' The deploy takes the database from --db-name, --db-user and --db-password.',
                0,
                $e
            );
        }
    }

    /**
     * Download the core files to $targetPath (the blueprint's release ZIP, else its preferred version,
     * else the latest), unless Omeka S is already there. Needs no database.
     */
    public function download(Blueprint $blueprint, string $targetPath): void
    {
        if ($this->command->isOmekaDir($targetPath)) {
            $this->reporter->note("Core already present at {$targetPath}");
            return;
        }
        $this->reporter->note('Downloading Omeka S core ...');
        $version = $blueprint->preferredOmekaVersion();
        $source = $blueprint->installSource();
        if ($version === null && $source === null) {
            Offline::assertOnline(
                'look up the latest Omeka S version',
                'set preferredVersions.omeka (or ' . SourceFields::CORE_SOURCE . ') in the blueprint'
            );
        }
        $this->runSubcommand('core:download', fn($c) => $c->execute($version, $targetPath, true, false, $source));
    }

    public function reportDryRun(Blueprint $blueprint): void
    {
        $this->reporter->section('Core');
        $version = $blueprint->preferredOmekaVersion() ?? 'latest';
        $from = $blueprint->installSource() !== null ? ' from ' . basename($blueprint->installSource()) : '';
        $this->reporter->note("Would ensure the Omeka S core ({$version}) is downloaded{$from} and installed");
        $this->reporter->note('Would write database.ini if it configures no database, and install Omeka S (an installed one is refused; --force resets it, deprecated)');
    }

    /**
     * Refuse to deploy onto an already-installed instance without --force; refuse a sync onto one
     * that is not installed at all.
     */
    public function assertExistingInstallDeployable(bool $force): void
    {
        $path = $this->command->resolveOmekaPath();
        if (!$this->isInstalled($path)) {
            throw new Exception("Omeka S is not installed at {$path}. Omit '--skip core' to install it.");
        }
        if (!$force) {
            throw new Exception("Omeka S is already installed at {$path}. Pass --force to deploy onto it.");
        }
    }

    /**
     * Whether Omeka S is installed at $path: core:status --is-installed's answer (0 yes, 1 no). It runs in
     * a child process because this process must not start Omeka S yet: the reset and the in-process
     * core:install would see a stale "installed" status, and the module phase reads the module list.
     *
     * @param array<string, mixed> $globalOverrides Global options for the child (e.g. its basePath)
     *
     * @throws Exception When core:status could not tell (its own error was printed above)
     */
    private function isInstalled(string $path, array $globalOverrides = []): bool
    {
        $exitCode = $this->command->runInNewProcess(['core:status', '--is-installed'], [...$globalOverrides, 'nested' => true]);
        return match ($exitCode) {
            0 => true,
            1 => false,
            default => throw new Exception(
                "Could not check whether Omeka S is installed at {$path} (core:status exited with {$exitCode}). "
                . 'If its database does not exist yet, create it and grant access first: deploy does not create databases.'
            ),
        };
    }

    private function runSubcommand(string $name, callable $call): void
    {
        $cmd = $this->command->app()->commands()[$name] ?? null;
        if (!$cmd instanceof AbstractCommand) {
            throw new Exception("Required command '{$name}' is not available.");
        }
        $call($cmd->nested());
    }
}
