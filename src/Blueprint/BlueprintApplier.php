<?php
namespace OSC\Blueprint;

use OSC\Omeka\OmekaInstance;
use OSC\Omeka\ModuleApi;
use OSC\Helper\Config\ItemImportConfig;
use OSC\Helper\Config\VocabularyConfig;
use OSC\Source\Location;
use Exception;
use InvalidArgumentException;
use Omeka\Module\Manager as ModuleManager;
use OSC\Addon\AddonType;
use OSC\Addon\InstalledAddons;
use OSC\Cli\Reporter;
use OSC\Commands\AbstractCommand;
use OSC\Addon\AddonReference;
use OSC\Downloader\ZipDownloader;
use OSC\Exceptions\AddonExistsException;
use OSC\Exceptions\WarningException;
use OSC\Helper\Config\MediaConfig;
use OSC\Helper\Config\SiteConfig;
use OSC\Helper\Path;
use OSC\Helper\ResourceFetcher;
use OSC\Omeka\SiteApi;
use OSC\Resource\ResourceImportException;
use OSC\Resource\SimpleContentMapper;
use Throwable;

/**
 * Apply a resolved blueprint to an Omeka S instance by driving the existing CLI commands in order:
 * modules, themes, files, vocabularies, resource templates, users, sites, settings.
 *
 * Most phases run in-process. Modules are special: every module is downloaded first (a filesystem step
 * that needs no bootstrap), then each module is installed/enabled in its OWN fresh process. A module's
 * services register only at a bootstrap where it is active, so a module that depends on another (e.g.
 * on Common) must be installed in a process where that dependency is already active — which per-module
 * processes guarantee, since each module is listed after the ones it depends on. Relative asset paths
 * (file/vocabulary/resource-template sources) are already resolved by BlueprintLoader against the
 * source that declared them, so the applier uses them as-is.
 */
class BlueprintApplier
{
    /** Human-readable phase names for the per-phase status lines. */
    private const PHASE_LABELS = [
        'modules'           => 'Modules',
        'themes'            => 'Themes',
        'files'             => 'Files',
        'vocabularies'      => 'Vocabularies',
        'resourceTemplates' => 'Resource templates',
        'users'             => 'Users',
        'sites'             => 'Sites',
        'itemSets'          => 'Item sets',
        'items'             => 'Items',
        'settings'          => 'Settings',
    ];

    /** @var array<int,array{kind: string, label: string, message: string}> Entries left out by onError: skip */
    private array $skipped = [];

    /**
     * @param AbstractCommand $command  The invoking command (for command lookup and the Omeka S path)
     * @param Reporter        $reporter The invoking command's messages; sub-commands run at its verbosity
     * @param bool            $dryRun   Report actions without performing them
     * @param bool            $update   Re-download/overwrite and update existing resources
     * @param string[]        $skip     Phases the user asked to skip (reported as skipped)
     * @param string[]        $defer    Phases handled in another stage of a multi-process deploy (silent)
     */
    public function __construct(
        private AbstractCommand $command,
        private Reporter $reporter,
        private bool $dryRun = false,
        private bool $update = false,
        private array $skip = [],
        private array $defer = [],
    ) {
    }

    public function apply(Blueprint $blueprint): void
    {
        $this->applyModulesAndThemes($blueprint);
        $this->applyConfiguration($blueprint);
    }

    /**
     * The entries left out because they failed and said `"onError": "skip"`, since the last call.
     *
     * @return array<int,array{kind: string, label: string, message: string}>
     */
    public function takeSkipped(): array
    {
        $skipped = $this->skipped;
        $this->skipped = [];
        return $skipped;
    }

    /**
     * The phases that add code and files to the instance: modules, themes and files. Files come last,
     * so they can land inside a module or theme, and before configuration, which may read them.
     */
    public function applyModulesAndThemes(Blueprint $blueprint): void
    {
        $this->runPhase('modules', $blueprint->modules(), fn($d) => $this->applyModules($d));
        $this->runPhase('themes', $blueprint->themes(), fn($d) => $this->applyThemes($d));
        $this->runPhase('files', $blueprint->files(), fn($d) => $this->applyFiles($d));
    }

    /**
     * The phases that only put files on disk, for an instance that is installed later (e.g. a Docker
     * image): modules are downloaded but not installed, themes and files as in a deploy. Needs no
     * database and no Omeka bootstrap.
     */
    public function applyDownloads(Blueprint $blueprint): void
    {
        $this->runPhase('modules', $blueprint->modules(), fn($d) => $this->downloadModules(array_map([$this, 'normalizeModule'], $d)));
        $this->runPhase('themes', $blueprint->themes(), fn($d) => $this->applyThemes($d));
        $this->runPhase('files', $blueprint->files(), fn($d) => $this->applyFiles($d));
    }

    /**
     * The phases that configure the instance (and may need the modules' services): vocabularies,
     * resource templates, users, sites, content (item sets, then items) and settings.
     */
    public function applyConfiguration(Blueprint $blueprint): void
    {
        $this->runPhase('vocabularies', $blueprint->vocabularies(), fn($d) => $this->applyVocabularies($d));
        $this->runPhase('resourceTemplates', $blueprint->resourceTemplates(), fn($d) => $this->applyResourceTemplates($d));
        $this->runPhase('users', $blueprint->users(), fn($d) => $this->applyUsers($d));
        $this->runPhase('sites', $blueprint->sites(), fn($d) => $this->applySites($d));
        // simple entries first, then the CLI's own JSON-LD entries, each in blueprint order
        $this->runPhase(
            'itemSets',
            $this->contentEntries($blueprint->itemSets(), $blueprint->extensionItemSets()),
            fn($d) => $this->applyContent('item-set:import', 'item set', $d)
        );
        $this->runPhase(
            'items',
            $this->contentEntries($blueprint->items(), $blueprint->extensionItems()),
            fn($d) => $this->applyContent('item:import', 'item', $d)
        );
        $this->runPhase('settings', $blueprint->settings(), fn($d) => $this->applySettings($d));
    }

    private function runPhase(string $name, mixed $data, callable $run): void
    {
        $label = self::PHASE_LABELS[$name] ?? $name;

        // handled in another stage of a multi-process deploy: stay silent here, it is not skipped
        if (in_array($name, $this->defer, true)) {
            return;
        }
        if (in_array($name, $this->skip, true)) {
            $this->reporter->section($label, null, 'skipped (--skip)');
            return;
        }
        if (empty($data)) {
            $this->reporter->section($label, null, 'nothing to do');
            return;
        }
        $this->reporter->section($label);
        $run($data);
    }

    // --- modules ---------------------------------------------------------------------------------

    private function applyModules(array $modules): void
    {
        $modules = array_map([$this, 'normalizeModule'], $modules);
        $this->downloadModules($modules);
        $this->installModules($modules);
    }

    /**
     * Download every module, whatever its state (one already on disk is used as is, whatever its source).
     *
     * @param array $modules Normalized modules
     */
    private function downloadModules(array $modules): void
    {
        foreach ($modules as $module) {
            // re-download when --update, or when a pinned version differs from what is on disk
            $force = $this->update || ($this->installed()?->versionDiffers(AddonType::Module, $module['name'], $module['version']) ?? false);
            if (!$force && ($this->installed()?->exists(AddonType::Module, $module['name']) ?? false)) {
                $this->reporter->note("{$module['name']}: already present, nothing to download");
                continue;
            }
            $reference = AddonReference::fromLoaded($module['name'], $module['source'], $module['version']);
            if ($this->dryRun) {
                $this->reporter->note("would download module '{$module['name']}' ({$reference->display()})");
                continue;
            }
            try {
                $this->run('module:download', fn($c) => $c->execute($reference, $force), false);
            } catch (AddonExistsException) {
                $this->reporter->note("{$module['name']}: already present at the required version, skipping (use --update to replace)");
            }
        }
    }

    /**
     * Install + enable each module in its OWN process, in blueprint order. A module's services register
     * only at a bootstrap where it is active, so a dependent (e.g. on Common) must be installed in a
     * fresh process where its dependency is already active. Blueprint order lists dependencies first,
     * so processing one module per process satisfies that.
     *
     * @param array $modules Normalized modules
     */
    private function installModules(array $modules): void
    {
        if ($this->dryRun) {
            foreach ($modules as $module) {
                if ($module['name'] === '' || !in_array($module['state'], ['install', 'activate'], true)) {
                    continue;
                }
                $this->reporter->note("would install module '{$module['name']}'");
                if ($module['state'] === 'activate') {
                    $this->reporter->note("would enable module '{$module['name']}'");
                }
            }
            return;
        }

        // snapshot current states once, to skip modules already in their target state (cheap re-deploys)
        $moduleApi = $this->newModuleApi($this->command->getBootstrappedOmekaInstance());
        foreach ($modules as $module) {
            $name = $module['name'];
            $state = $module['state'];
            if ($name === '' || !in_array($state, ['install', 'activate'], true)) {
                continue;
            }

            $onDisk = $moduleApi->getModule($name);
            $isInstalled = $onDisk && in_array(
                $onDisk->getState(),
                [ModuleManager::STATE_ACTIVE, ModuleManager::STATE_NOT_ACTIVE],
                true
            );
            $isActive = $onDisk && $onDisk->getState() === ModuleManager::STATE_ACTIVE;

            if (!$isInstalled) {
                // install also activates the module in Omeka S
                $this->runModuleStep('module:install', $name);
            } elseif ($state === 'activate' && !$isActive) {
                // already installed but inactive: activate it
                $this->runModuleStep('module:enable', $name);
            }
        }
    }

    /**
     * Run a module operation in a fresh process, so the module's services are available to the modules
     * processed after it. Throws when the child process fails.
     */
    private function runModuleStep(string $command, string $id): void
    {
        $exitCode = $this->command->runInNewProcess([$command, $id], ['nested' => true]);
        if ($exitCode !== 0) {
            throw new Exception("'{$command} {$id}' failed (exit code {$exitCode}).");
        }
    }

    private function normalizeModule(mixed $module): array
    {
        if (is_string($module)) {
            return ['name' => $module, 'state' => 'activate', 'source' => null, 'version' => null];
        }
        return [
            'name'    => $module['name'] ?? '',
            'state'   => $module['state'] ?? 'activate',
            'source'  => $module['source'] ?? null,
            'version' => $module['version'] ?? null,
        ];
    }

    // --- themes ----------------------------------------------------------------------------------

    private function applyThemes(array $themes): void
    {
        foreach ($themes as $theme) {
            $theme = (is_string($theme) ? ['name' => $theme] : $theme) + ['name' => '', 'source' => null, 'version' => null];
            $force = $this->update || ($this->installed()?->versionDiffers(AddonType::Theme, $theme['name'], $theme['version']) ?? false);
            // e.g. the default theme (ships with the core) or a mounted one
            if (!$force && ($this->installed()?->exists(AddonType::Theme, $theme['name']) ?? false)) {
                $this->reporter->note("{$theme['name']}: already present, nothing to download");
                continue;
            }
            $reference = AddonReference::fromLoaded($theme['name'], $theme['source'], $theme['version']);
            // `name` is the theme's folder: a sourced theme is installed there (a repository theme keeps
            // the repository's folder name)
            $dir = $theme['source'] !== null ? $theme['name'] : null;
            if ($this->dryRun) {
                $this->reporter->note("would download theme '{$theme['name']}' ({$reference->display()})" . ($dir !== null ? " into themes/{$dir}" : ''));
                continue;
            }
            try {
                $this->run('theme:download', fn($c) => $c->execute($reference, $force, false, $dir), false);
            } catch (AddonExistsException) {
                $this->reporter->note("{$theme['name']}: already present at the required version, skipping (use --update to replace)");
            }
        }
    }

    // --- files -----------------------------------------------------------------------------------

    private function applyFiles(array $files): void
    {
        foreach ($files as $file) {
            $destination = $this->safeDestination((string) ($file['destination'] ?? ''));
            // $source was already resolved by the loader against the source that declared it
            $source = (string) ($file['source'] ?? '');
            $extract = (bool) ($file['extract'] ?? false);
            if ($this->dryRun) {
                $this->reporter->note('would ' . ($extract ? 'extract' : 'copy') . " '{$source}' to '{$destination}'");
                continue;
            }
            $target = $this->command->resolveOmekaPath() . '/' . $destination;
            if ($extract) {
                $tmp = (new ZipDownloader(Location::fromResolved($source)))->download();
                try {
                    // a single top-level directory is stripped, as with add-on archives
                    $entries = array_values(array_diff(scandir($tmp) ?: [], ['.', '..']));
                    $root = count($entries) === 1 && is_dir("{$tmp}/{$entries[0]}") ? "{$tmp}/{$entries[0]}" : $tmp;
                    Path::copyFolder($root, $target);
                } finally {
                    Path::removeFolder($tmp);
                }
            } else {
                Path::ensureDir(dirname($target), 0755);
                Path::writeFile($target, ResourceFetcher::fetch(Location::fromResolved($source)));
            }
            $this->reporter->success("File '{$destination}' " . ($extract ? 'extracted' : 'written') . '.');
        }
    }

    /**
     * A files[].destination, checked to stay inside the Omeka S root: relative, without '..'
     * segments. The schema enforces the same rule; this guards blueprints that skipped validation.
     *
     * @throws \InvalidArgumentException
     */
    private function safeDestination(string $destination): string
    {
        $segments = explode('/', str_replace('\\', '/', $destination));
        if ($destination === '' || $segments[0] === '' || preg_match('/^[A-Za-z]:/', $destination) || in_array('..', $segments, true)) {
            throw new \InvalidArgumentException("Unsafe file destination '{$destination}': it must be a path inside the Omeka S root.");
        }
        return $destination;
    }

    // --- vocabularies ----------------------------------------------------------------------------

    private function applyVocabularies(array $vocabularies): void
    {
        $cmd = $this->requireCommand('vocabulary:import');

        foreach ($vocabularies as $vocabulary) {
            $label = $vocabulary['label'] ?? $vocabulary['prefix'] ?? '?';
            if ($this->dryRun) {
                $this->reporter->note("would import vocabulary '{$label}'");
                continue;
            }

            // a blueprint vocabulary entry is an importer config: hand it to the importer as one, so
            // inline and $import-referenced configs follow one code path. Its `source` was already
            // resolved by the loader against the file that declared it, so no file rules apply again.
            try {
                $cmd->execute(VocabularyConfig::fromArray($vocabulary), $this->update);
            } catch (WarningException $e) {
                // e.g. the vocabulary already exists and --update was not requested
                $this->reporter->warning("  {$label}: " . $e->getMessage());
            }
        }
    }

    // --- resource templates ----------------------------------------------------------------------

    private function applyResourceTemplates(array $templates): void
    {
        foreach ($templates as $template) {
            $source = $template['source'] ?? null;
            if (!$source) {
                throw new InvalidArgumentException("A resource template entry without 'source' cannot be applied.");
            }
            $label = $template['label'] ?? basename((string) $source);
            if ($this->dryRun) {
                $this->reporter->note("would import resource template '{$label}'");
                continue;
            }
            // $source was already resolved by the loader against the source that declared it
            $ignoreDeps = (bool) ($template['ignoreDeps'] ?? false);
            $this->run(
                'resource-template:import',
                fn($c) => $c->execute($source, null, $template['label'] ?? null, $this->update, $ignoreDeps)
            );
        }
    }

    // --- users -----------------------------------------------------------------------------------

    private function applyUsers(array $users): void
    {
        foreach ($users as $user) {
            $email = $user['email'] ?? null;
            if (!$email) {
                throw new InvalidArgumentException("A user entry without 'email' cannot be applied.");
            }
            $name = $user['username'] ?? $user['name'] ?? $email;
            $role = $user['role'] ?? 'author';
            $password = $user['password'] ?? null;
            $isInactive = array_key_exists('isActive', $user) ? !$user['isActive'] : false;

            if ($this->dryRun) {
                $this->reporter->note("would create user '{$email}' ({$role})");
                continue;
            }
            // ignoreExisting = true keeps apply idempotent
            $this->run('user:add', fn($c) => $c->execute($email, $name, $role, $password, $isInactive, false, true));
        }
    }

    // --- sites -----------------------------------------------------------------------------------

    /**
     * Create the missing sites; an existing site (matched by slug, else title) is updated only with
     * --update. Permissions are only ever added, or changed with --update: never removed.
     */
    private function applySites(array $sites): void
    {
        $siteApi = $this->siteApi();
        foreach ($sites as $site) {
            $title = $site['title'] ?? null;
            if (!$title) {
                throw new InvalidArgumentException("A site entry without 'title' cannot be applied.");
            }
            $slug = $site['slug'] ?? null;
            $label = $slug ?? $title;

            $existing = null;
            if ($siteApi) {
                $existing = $slug !== null ? $siteApi->findSiteBySlug($slug) : $siteApi->findSiteByTitle($title);
            }

            if ($existing === null) {
                $this->createSite($site, $title, $slug, $label);
                $current = [];
            } else {
                $this->updateSite($site, (string) $existing->id(), $label);
                $current = $siteApi->getPermissionMap($existing);
            }

            // pass the site:* commands the id of the site matched here: a slug of digits may also be
            // another site's id. A created site is read back (without a slug, Omeka derived one).
            $ref = $existing?->id();
            if ($ref === null && !$this->dryRun) {
                $ref = ($slug !== null ? $siteApi->findSiteBySlug($slug) : $siteApi->findSiteByTitle($title))?->id();
            }
            $this->applySitePermissions($site['permissions'] ?? [], (string) $ref, $label, $current);
        }
    }

    private function createSite(array $site, string $title, ?string $slug, string $label): void
    {
        if ($this->dryRun) {
            $this->reporter->note("would create site '{$label}'");
            return;
        }
        $this->run('site:add', fn($c) => $c->execute(
            $title,
            $slug,
            $site['summary'] ?? null,
            $site['theme'] ?? null,
            !($site['isPublic'] ?? true),
            (bool) ($site['setAsDefault'] ?? false),
            (bool) ($site['assignNewItems'] ?? true),
            null,
            false,
            false
        ));
    }

    /** With --update, bring an existing site's fields in line with the blueprint. */
    private function updateSite(array $site, string $existingId, string $label): void
    {
        if (!$this->update) {
            $this->reporter->warning("site '{$label}' already exists, skipping (use --update to update it).");
            return;
        }
        if ($this->dryRun) {
            $this->reporter->note("would update site '{$label}'");
            return;
        }
        $isPublic = (bool) ($site['isPublic'] ?? true);
        // assignNewItems changes only when the blueprint gives it
        $assignNewItems = isset($site['assignNewItems']) ? (bool) $site['assignNewItems'] : null;
        $this->run('site:update', fn($c) => $c->execute(
            $existingId,
            $site['title'],
            null,
            $site['summary'] ?? '',
            $site['theme'] ?? SiteConfig::DEFAULT_THEME,
            $isPublic,
            !$isPublic,
            (bool) ($site['setAsDefault'] ?? false),
            $assignNewItems === true,
            $assignNewItems === false,
            false,
            false
        ));
    }

    /**
     * @param array                $permissions The blueprint permissions of the site
     * @param string               $ref         Id the site:* commands identify the site by
     * @param string               $label       The site, for messages
     * @param array<string,string> $current     Lower-cased email => role the site has now
     */
    private function applySitePermissions(array $permissions, string $ref, string $label, array $current): void
    {
        foreach ($permissions as $permission) {
            $email = $permission['user'] ?? null;
            if (!$email) {
                throw new InvalidArgumentException("Site '{$label}': a permission without 'user' cannot be applied.");
            }
            // Omeka silently drops a permission without a role
            $role = $permission['role'] ?? 'viewer';
            $have = $current[strtolower($email)] ?? null;
            if ($have === $role) {
                continue;
            }
            if ($have !== null && !$this->update) {
                $this->reporter->warning(
                    "site '{$label}': '{$email}' has the {$have} role, the blueprint asks for {$role} (use --update to change it)."
                );
                continue;
            }
            if ($this->dryRun) {
                $this->reporter->note("would grant '{$email}' the {$role} role on site '{$label}'");
                continue;
            }
            $this->run('site:set-permission', fn($c) => $c->execute($ref, $email, $role));
        }
    }

    /** A module API on the instance (the seam tests replace). */
    protected function newModuleApi(OmekaInstance $instance): ModuleApi
    {
        return new ModuleApi($instance);
    }

    /** A site API on the instance (the seam tests replace). */
    protected function newSiteApi(OmekaInstance $instance): SiteApi
    {
        return new SiteApi($instance);
    }

    /**
     * The site API, to read the instance's current sites. A dry run may target an instance that is
     * not installed yet (the core phase only reported what it would do): then no site exists yet.
     */
    private function siteApi(): ?SiteApi
    {
        try {
            return $this->newSiteApi($this->command->getOmekaInstance());
        } catch (Throwable $e) {
            if ($this->dryRun) {
                return null;
            }
            throw $e;
        }
    }

    // --- settings --------------------------------------------------------------------------------

    private function applySettings(array $settings): void
    {
        foreach ($settings as $id => $value) {
            if ($this->dryRun) {
                $this->reporter->note("would set '{$id}'");
                continue;
            }
            // json_encode round-trips losslessly through config:set's convertStringToType()
            $this->run('config:set', fn($c) => $c->execute((string) $id, json_encode($value)));
        }
    }

    // --- item sets and items --------------------------------------------------------------------

    /**
     * The shared and the extension entries of a content phase, tagged with their notation: a shared
     * entry is 'simple' (title and fields) or 'source' (a JSON-LD file, spec v0.2.0).
     *
     * @return array<int,array{0: string, 1: array}> [['simple'|'source'|'extension', entry], ...]
     */
    private function contentEntries(array $shared, array $extension): array
    {
        return array_merge(
            array_map(fn($entry) => self::sharedEntry(is_array($entry) ? $entry : []), array_values($shared)),
            array_map(fn($entry) => ['extension', is_array($entry) ? $entry : []], array_values($extension))
        );
    }

    /** @return array{0: string, 1: array} A shared content entry tagged 'source' or 'simple'. */
    private static function sharedEntry(array $entry): array
    {
        return [isset($entry['source']) ? 'source' : 'simple', $entry];
    }

    /**
     * Import each entry with item:import / item-set:import (as an ItemImportConfig), so deploy and the
     * commands share one import path. A simple entry is mapped onto portable JSON-LD first (SimpleContentMapper); a
     * shared `source` entry is its file with its title, sites and media; an extension entry already is an
     * import config. An item and its media are created together, all or
     * nothing; an existing item or item set is skipped with a warning (deploy goes on).
     *
     * An entry that cannot be imported (an unknown vocabulary, property, class, template or data type,
     * a media file that fails, a reference that matches no record or several) stops the deploy, unless
     * it says `"onError": "skip"`: then it is left out with a warning. A skipped entry is not created,
     * so an entry that refers to it fails in turn, and its own onError decides.
     *
     * @param array<int,array{0: string, 1: array}> $entries See contentEntries()
     */
    private function applyContent(string $command, string $kind, array $entries): void
    {
        foreach ($entries as [$form, $entry]) {
            [$onError, $entry] = OnError::split($entry);
            $label = $form === 'simple'
                ? (string) ($entry['title'] ?? '?')
                : (string) ($entry['title'] ?? basename((string) ($entry['source'] ?? '?')));
            if ($this->dryRun) {
                // no instance query: on a fresh instance the blueprint's vocabularies are not there yet
                $this->reporter->note("would import {$kind} '{$label}'");
                continue;
            }
            // a missing command is not the entry's fault: it stops the deploy whatever onError says
            $cmd = $this->requireCommand($command);
            $this->attempt($onError, $kind, $label, fn() => $this->importContent($cmd, $form, $kind, $label, $entry));
        }
    }

    /**
     * Import one content entry.
     *
     * @param array $entry The entry, without onError
     */
    private function importContent(AbstractCommand $cmd, string $form, string $kind, string $label, array $entry): void
    {
        $temp = [];
        try {
            if ($form === 'simple') {
                [$document, $media] = $kind === 'item'
                    ? SimpleContentMapper::item($entry)
                    : [SimpleContentMapper::itemSet($entry), []];
                $temp[] = $documentFile = Path::createTempFile('bp-item-');
                Path::writeFile($documentFile, json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                $config = ['source' => $documentFile, 'title' => $label, 'media' => array_map(fn(MediaConfig $m) => $m->toArray(), $media)];
                if ($kind === 'item') {
                    // no sites: the default site, as in the shared format (not every site that takes new items)
                    $config['sites'] = array_values(array_filter((array) ($entry['sites'] ?? []), 'is_string'));
                }
            } elseif ($form === 'source') {
                $config = array_filter(['source' => $entry['source'], 'title' => $entry['title'] ?? null], fn($value) => $value !== null);
                if ($kind === 'item') {
                    // given sites replace the file's o:site ([] = the default site); absent, the file's stay
                    if (isset($entry['sites'])) {
                        $config['sites'] = array_values(array_filter((array) $entry['sites'], 'is_string'));
                    }
                    $config['media'] = array_map(fn(MediaConfig $m) => $m->toArray(), SimpleContentMapper::media($entry));
                }
            } else {
                $config = $entry;
            }
            // the entry's sources were resolved by the loader: the config object, not a config file
            $this->runCommand($cmd, fn($c) => $c->execute(null, ItemImportConfig::fromArray($config)));
        } finally {
            foreach ($temp as $file) {
                @unlink($file);
            }
        }
    }

    /**
     * Run $operation for one entry; when it fails and the entry says skip, warn, remember the entry and
     * go on. Only exceptions are skipped: an \Error is a bug, and a WarningException never gets here
     * (run() reports it as a note: an existing record is not an error).
     */
    private function attempt(OnError $onError, string $kind, string $label, callable $operation): void
    {
        try {
            $operation();
        } catch (Exception $e) {
            if ($onError !== OnError::Skip) {
                throw $e;
            }
            $message = $e instanceof ResourceImportException ? implode('; ', $e->problems()) : $e->getMessage();
            $this->reporter->warning("skipped {$kind} '{$label}': {$message}");
            $this->skipped[] = ['kind' => $kind, 'label' => $label, 'message' => $message];
        }
    }

    // --- helpers ---------------------------------------------------------------------------------

    private function run(string $name, callable $call, bool $catchWarnings = true): void
    {
        $this->runCommand($this->requireCommand($name), $call, $catchWarnings);
    }

    /**
     * A registered command, marked nested: its detail needs -v, so the deploy's output stays an overview.
     *
     * @throws Exception When the command is not registered
     */
    private function requireCommand(string $name): AbstractCommand
    {
        $cmd = $this->command->app()->commands()[$name] ?? null;
        if (!$cmd instanceof AbstractCommand) {
            throw new Exception("Required command '{$name}' is not available.");
        }
        return $cmd->nested();
    }

    private function runCommand(AbstractCommand $cmd, callable $call, bool $catchWarnings = true): void
    {
        if (!$catchWarnings) {
            $call($cmd);
            return;
        }
        try {
            $call($cmd);
        } catch (WarningException $e) {
            // a non-fatal advisory (e.g. "already exists, use --update"): keep apply idempotent
            $this->reporter->warning($e->getMessage());
        }
    }

    /**
     * The add-ons on disk in the target instance, or null when its path cannot be resolved (e.g. a
     * dry run against an instance that is not there yet): then nothing is on disk.
     */
    private function installed(): ?InstalledAddons
    {
        try {
            return new InstalledAddons($this->command->resolveOmekaPath());
        } catch (Throwable) {
            return null;
        }
    }
}
