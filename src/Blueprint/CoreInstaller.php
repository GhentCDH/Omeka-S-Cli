<?php
namespace OSC\Blueprint;

use Exception;
use OSC\Cli\Reporter;
use OSC\Commands\AbstractCommand;
use OSC\Helper\Config\DatabaseConfig;
use OSC\Helper\Config\UserConfig;
use OSC\Helper\Offline;
use OSC\Helper\Path;
use PDO;
use Throwable;

/**
 * The deploy "core" phase: download the Omeka S core (if absent), write database.ini, reset an
 * existing install (with --force) and install the core.
 *
 * Detection and reset use a raw PDO connection (no Omeka bootstrap); the install runs in-process,
 * which boots Omeka on the freshly reset/empty database — the standard single-process install path.
 * A helper for {@see \OSC\Commands\Blueprint\DeployCommand}; it drives the existing core:* commands
 * through the invoking command.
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
     * Whether a database.ini holds real credentials (a dbname and a user). A missing file, or Omeka's
     * empty template, has none. A file that cannot be read or parsed is an error, never "none": that
     * would overwrite it.
     *
     * @internal public for the tests
     *
     * @throws \RuntimeException When the file exists but cannot be read or parsed
     */
    public static function hasCredentials(string $iniPath): bool
    {
        if (!file_exists($iniPath)) {
            return false;
        }
        $existing = Path::readIniFile($iniPath, false, "Could not load the database configuration file '{$iniPath}'");
        return !empty($existing['dbname']) && !empty($existing['user']);
    }

    /**
     * Ensure the core is downloaded, configured and installed at $targetPath.
     */
    public function run(Blueprint $blueprint, string $targetPath, DatabaseConfig $database, UserConfig $admin, bool $force): void
    {
        $this->reporter->section('Core');

        // 1. core files
        $this->download($blueprint, $targetPath);

        // 2. database.ini. Omeka's core zip ships an empty template, so "the file exists" is not
        //    enough: write our credentials whenever the current file has none (fresh install), and
        //    keep it only when it already holds real credentials (a reset reuses them).
        $iniPath = $targetPath . '/config/database.ini';
        if (!self::hasCredentials($iniPath)) {
            $this->reporter->note('Writing database.ini ...');
            $database->writeIniFile($iniPath);
        }

        // 3. detect an existing install and reset it (guarded by --force)
        $pdo = $this->connect($database);
        if ($this->hasOmekaTables($pdo)) {
            if (!$force) {
                throw new Exception(
                    "Omeka S is already installed at {$targetPath}. Pass --force to reset it "
                    . '(this deletes all data), or --skip core to deploy onto it.'
                );
            }
            $this->reporter->note('Resetting the database (dropping all tables) ...');
            $this->dropAllTables($pdo);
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
        $this->reporter->note('Would write database.ini if missing, and reset the database if it is already installed (with --force)');
    }

    /**
     * Refuse to deploy onto an already-installed instance without --force; refuse a sync onto one
     * that is not installed at all.
     */
    public function assertExistingInstallDeployable(?DatabaseConfig $database, bool $force): void
    {
        $path = $this->command->resolveOmekaPath();
        if ($database === null) {
            // Booting Omeka here would freeze the module list before the modules phase.
            $exitCode = $this->command->runInNewProcess(['core:status', '--is-installed']);
            if ($exitCode !== 0) {
                throw new Exception("Could not confirm an existing Omeka S installation at {$path} (core:status exited with {$exitCode}).");
            }
        } elseif (!$this->hasOmekaTables($this->connect($database))) {
            throw new Exception("Omeka S is not installed at {$path}. Omit '--skip core' to install it.");
        }
        if (!$force) {
            throw new Exception("Omeka S is already installed at {$path}. Pass --force to deploy onto it.");
        }
    }

    // ── database helpers (raw PDO, no Omeka bootstrap) ────────────────────────────────────────────

    /** A connection to the deploy's database, with what to do when there is none. */
    private function connect(DatabaseConfig $database): PDO
    {
        try {
            return $database->connect();
        } catch (Throwable $e) {
            throw new Exception(
                "Cannot connect to database '{$database->getDbname()}' at '{$database->getHost()}'. "
                . 'Create it and grant access before deploying (deploy does not create databases). '
                . 'Original error: ' . $e->getMessage()
            );
        }
    }

    private function hasOmekaTables(PDO $pdo): bool
    {
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        // "setting" is a core Omeka S table; its presence means the schema is installed
        return in_array('setting', $tables, true);
    }

    private function dropAllTables(PDO $pdo): void
    {
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        if (!$tables) {
            return;
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $table) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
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
