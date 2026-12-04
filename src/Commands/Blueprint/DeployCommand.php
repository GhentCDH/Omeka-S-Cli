<?php
namespace OSC\Commands\Blueprint;

use Exception;
use OSC\Blueprint\BlueprintApplier;
use OSC\Blueprint\CoreInstaller;
use OSC\Helper\Config\DatabaseConfig;
use OSC\Helper\Config\UserConfig;
use OSC\Helper\Path;

class DeployCommand extends AbstractBlueprintCommand
{
    /** All phases, in deploy order. */
    private const PHASES = ['core', 'modules', 'themes', 'files', 'vocabularies', 'resourceTemplates', 'users', 'sites', 'itemSets', 'items', 'settings'];

    /** Phases handled in the current process (no active-module services required). */
    private const IN_PROCESS_PHASES = ['modules', 'themes', 'files'];

    /**
     * The deploy as the user sees it: two numbered stages, each grouping phases. Independent of the
     * process boundaries a deploy needs internally (after the core install, after the modules).
     */
    private const STAGES = [
        1 => ['title' => 'Install core, modules, themes and files', 'phases' => ['core', 'modules', 'themes', 'files']],
        2 => [
            'title'  => 'Configure vocabularies, resource templates, users, sites, content and settings',
            'phases' => ['vocabularies', 'resourceTemplates', 'users', 'sites', 'itemSets', 'items', 'settings'],
        ],
    ];

    /** A deploy shows outcomes by default; -v adds the sub-commands' detail, -vv debug output. */
    protected const DEFAULT_VERBOSITY = self::VERBOSITY_OUTCOMES;

    public function __construct()
    {
        parent::__construct('blueprint:deploy', 'Deploy an Omeka S site from a blueprint');
        $this->argument('<source>', 'Path or URL to the blueprint (jsonc allowed)');
        $this->option('-u --update', 'Re-download and update resources that already exist', 'boolval', false);
        $this->option('-f --force', 'Allow deploying onto an installed instance (resets it when the core phase runs)', 'boolval', false);
        $this->option(
            '--skip',
            'Comma-separated phases to skip (core, modules, themes, files, vocabularies, resourceTemplates, users, sites, itemSets, items, settings)'
        );
        // internal: phases already applied by an earlier stage of a multi-process deploy; kept silent
        // rather than reported as skipped. Set automatically when the deploy re-executes itself.
        $this->option('--defer', 'Internal: phases already applied by a previous deploy stage');
        $this->optionRoot('Directory local blueprint references must stay inside (default: the blueprint\'s directory)');
        $this->option(
            '--self-contained',
            'Refuse a blueprint that has a source outside it (a repository name, git or remote reference): deploy a bundle offline',
            'boolval',
            false
        );
        $this->optionDryRun();

        // Core phase: database connection (secrets come from flags, never the blueprint)
        $this->option('--db-host', 'Database host (core phase)');
        $this->option('--db-port', 'Database port (core phase)');
        $this->option('--db-name', 'Database name (core phase)');
        $this->option('--db-user', 'Database user (core phase)');
        $this->option('--db-password', 'Database password (core phase)');

        // Core phase: administrator account. Flags win over the blueprint's install.admin.
        $this->option('--admin-name', 'Administrator name (core phase; default: install.admin.name, else Admin)');
        $this->option('--admin-email', 'Administrator e-mail (core phase; default: install.admin.email, else admin@example.com)');
        $this->option('--admin-password', 'Administrator password (core phase; default: install.admin.password, else admin)');

        $this->usage(
            'blueprint:deploy ./site.blueprint.jsonc --base-path /var/www/omeka-s --db-name omeka --db-user omeka --db-password secret<eol/>'
            . 'blueprint:deploy ./site.blueprint.jsonc --dry-run<eol/>'
            . 'blueprint:deploy ./bundle/blueprint.json --self-contained --base-path /var/www/omeka-s --db-name omeka --db-user omeka --db-password secret<eol/>'
            . 'blueprint:deploy ./site.blueprint.jsonc --skip core --force   (sync config onto an existing site)'
        );
    }

    public function execute(
        string $source,
        ?bool $update = false,
        ?bool $force = false,
        ?string $skip = null,
        ?string $defer = null,
        ?string $dbHost = null,
        ?string $dbPort = null,
        ?string $dbName = null,
        ?string $dbUser = null,
        ?string $dbPassword = null,
        ?string $adminName = null,
        ?string $adminEmail = null,
        ?string $adminPassword = null,
        ?string $root = null,
        ?bool $selfContained = false,
    ): void {
        $selfContained = (bool) $selfContained;
        $skipPhases = $this->parsePhases($skip);
        $deferPhases = $this->parsePhases($defer);

        // a later stage of a multi-process deploy: the first process already reported loading the
        // blueprint (and its warnings), so the continuation stays quiet about it
        $isContinuation = (bool) $deferPhases;

        $blueprint = $this->loadValidBlueprint(
            'deploy',
            $source,
            $root,
            $selfContained,
            $this->coreWillInstall($skipPhases, $deferPhases),
            $isContinuation
        );

        $dryRun = $this->isDryRun();
        $update = (bool) $update;
        $force = (bool) $force;

        if ($dryRun) {
            $this->warn('Dry run: no changes will be made.', true);
        }

        $core = new CoreInstaller($this, $this->reporter());
        $coreDeferred = in_array('core', $deferPhases, true);
        $coreRequested = !$coreDeferred && !in_array('core', $skipPhases, true);

        $this->announceStage(1, $deferPhases);

        // ── core phase ──────────────────────────────────────────────────────────────────────
        if ($coreRequested) {
            if ($dryRun) {
                $core->reportDryRun($blueprint);
                $skipPhases[] = 'core';
            } else {
                $basePath = $this->values()['basePath'] ?? null;
                if (!$basePath) {
                    throw new Exception(
                        'The core phase needs --base-path (where Omeka S is or will be installed). '
                        . "Use '--skip core' to deploy onto the current instance."
                    );
                }
                $targetPath = rtrim(Path::toAbsolutePath($basePath, $this->getCwd()), DIRECTORY_SEPARATOR);
                $database = DatabaseConfig::fromOmekaPath($targetPath, [
                    'host' => $dbHost, 'port' => $dbPort, 'dbname' => $dbName,
                    'username' => $dbUser, 'password' => $dbPassword,
                ]);
                $installAdmin = $blueprint->install()['admin'] ?? [];
                $admin = new UserConfig(
                    $adminName ?? $installAdmin['name'] ?? 'Admin',
                    $adminEmail ?? $installAdmin['email'] ?? 'admin@example.com',
                    $adminPassword ?? $installAdmin['password'] ?? 'admin',
                );

                $core->run($blueprint, $targetPath, $database, $admin, $force);

                // core is installed now: run the remaining phases in a fresh process so it is seen
                $this->reExecRemaining($source, $root, $skipPhases, $this->mergeSkip($deferPhases, ['core']), $update, $selfContained, 'Core installed');
                return;
            }
        } elseif (!$dryRun && !$coreDeferred) {
            // ── sync onto an existing instance ──
            $core->assertExistingInstallDeployable(DatabaseConfig::fromOmekaPath($this->getOmekaPath()), $force);
        }

        // ── remaining phases ────────────────────────────────────────────────────────────────
        // Installing modules only registers their services at the next Omeka bootstrap, so when the
        // blueprint installs modules do modules, themes and files here and the module-dependent phases
        // in a fresh process (same reason module:update shells out).
        $moduleBoundaryNeeded = !$dryRun
            && !in_array('modules', $skipPhases, true)
            && !in_array('modules', $deferPhases, true)
            && $blueprint->hasInstallableModules();

        if ($moduleBoundaryNeeded) {
            // stage 1: modules, themes and files here; the module-dependent phases are deferred to a
            // fresh process, since a module's services only register at the next Omeka bootstrap
            $stage1Defer = $this->mergeSkip($deferPhases, array_diff(self::PHASES, self::IN_PROCESS_PHASES));
            (new BlueprintApplier($this, $this->reporter(), false, $update, $skipPhases, $stage1Defer))->applyModulesAndThemes($blueprint);

            // stage 2: the deferred phases, now that the modules are active
            $stage2Defer = $this->mergeSkip($deferPhases, self::IN_PROCESS_PHASES);
            $this->reExecRemaining($source, $root, $skipPhases, $stage2Defer, $update, $selfContained, 'Modules ready');
            return;
        }

        $applier = new BlueprintApplier($this, $this->reporter(), $dryRun, $update, $skipPhases, $deferPhases);
        $applier->applyModulesAndThemes($blueprint);
        $this->announceStage(2, $deferPhases);
        $applier->applyConfiguration($blueprint);
        $this->reportSkipped($applier->takeSkipped());
        $this->ok($dryRun ? 'Dry run complete.' : 'Blueprint deployed.', true);
    }

    /**
     * Repeat the entries that `"onError": "skip"` left out, at the end where they are not missed. They
     * were the blueprint author's choice, so the deploy still succeeds (exit code 0).
     *
     * @param array<int,array{kind: string, label: string, message: string}> $skipped
     */
    private function reportSkipped(array $skipped): void
    {
        if (!$skipped) {
            return;
        }
        $count = count($skipped);
        $this->warn("Skipped {$count} " . ($count === 1 ? 'entry' : 'entries') . ' (onError: skip):', true);
        foreach ($skipped as $entry) {
            $this->warn("  - {$entry['kind']} '{$entry['label']}': {$entry['message']}", true);
        }
    }

    /**
     * Print a stage heading, in the process that starts the stage: a stage with a phase deferred
     * (already applied by an earlier process) was announced there.
     *
     * @param int      $stage The stage number (a key of STAGES)
     * @param string[] $defer Phases already applied by an earlier process
     */
    private function announceStage(int $stage, array $defer): void
    {
        if (array_intersect(self::STAGES[$stage]['phases'], $defer)) {
            return;
        }
        $count = count(self::STAGES);
        $this->heading("Phase {$stage}/{$count}: " . self::STAGES[$stage]['title']);
    }

    /**
     * Whether this process will download and install the core: the core phase runs and --base-path
     * does not already hold Omeka S (then the core files are kept).
     *
     * @param string[] $skip
     * @param string[] $defer
     */
    private function coreWillInstall(array $skip, array $defer): bool
    {
        if (in_array('core', $skip, true) || in_array('core', $defer, true)) {
            return false;
        }
        $basePath = $this->values()['basePath'] ?? null;
        if (!$basePath) {
            return true;
        }
        return !$this->isOmekaDir(rtrim(Path::toAbsolutePath($basePath, $this->getCwd()), DIRECTORY_SEPARATOR));
    }

    /**
     * @param string[] $skipPhases
     * @param string[] $add
     * @return string[]
     */
    private function mergeSkip(array $skipPhases, array $add): array
    {
        return array_values(array_unique(array_merge($skipPhases, $add)));
    }

    /**
     * Re-run deploy for the remaining phases in a fresh process (so just-installed core/modules are
     * active there). Phases already done are passed as --defer (silent), the user's --skip is carried
     * through, and $reason explains the reload. The blueprint root is carried too, so the new process
     * accepts the same references, and so is the self-contained check.
     *
     * @param string[] $skip
     * @param string[] $defer
     * @param bool     $selfContained Pass --self-contained on
     */
    private function reExecRemaining(
        string $source,
        ?string $root,
        array $skip,
        array $defer,
        bool $update,
        bool $selfContained,
        string $reason
    ): void
    {
        if (!array_diff(self::PHASES, $skip, $defer)) {
            $this->ok('Blueprint deployed.', true);
            return;
        }
        $arguments = ['blueprint:deploy', $source, '--force'];
        if ($skip) {
            $arguments[] = '--skip';
            $arguments[] = implode(',', $skip);
        }
        if ($defer) {
            $arguments[] = '--defer';
            $arguments[] = implode(',', $defer);
        }
        if ($update) {
            $arguments[] = '--update';
        }
        if ($root !== null) {
            $arguments[] = '--root';
            $arguments[] = $root;
        }
        if ($selfContained) {
            $arguments[] = '--self-contained';
        }
        $this->debug("{$reason}, continuing in a new process ...", true);
        $exitCode = $this->runInNewProcess($arguments);
        if ($exitCode !== 0) {
            throw new Exception("Deploying the remaining phases failed (exit code {$exitCode}).");
        }
    }
}
