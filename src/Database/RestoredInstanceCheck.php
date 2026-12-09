<?php

namespace OSC\Database;

use OSC\Addon\AddonType;
use OSC\Addon\AddonVersion;
use OSC\Addon\InstalledAddons;

/**
 * Compares a restored database with the code on disk: a dump from another instance (dev to
 * production) may need another Omeka S version, modules or themes. Each mismatch is a warning text.
 */
final class RestoredInstanceCheck
{
    /**
     * @param string|null $codeVersion The Omeka S version of the code (OmekaContext::version()), null when unknown
     */
    public function __construct(
        private readonly InstalledAddons $disk,
        private readonly ?string $codeVersion
    ) {
    }

    /** @return string[] the mismatches: the Omeka S version, then the modules and the themes, by name */
    public function findings(OmekaRecords $records): array
    {
        $findings = [];
        if ($records->version !== null && $this->codeVersion !== null && !AddonVersion::equals($records->version, $this->codeVersion)) {
            $findings[] = "The database is from Omeka S {$records->version}, the code is {$this->codeVersion}: run core:migrate.";
        }

        $modules = $records->modules;
        ksort($modules, SORT_STRING | SORT_FLAG_CASE);
        foreach ($modules as $name => $version) {
            $folder = $this->disk->find(AddonType::Module, (string) $name);
            if ($folder === null) {
                $findings[] = "Module {$name} {$version} is in the database but not in modules/.";
                continue;
            }
            $diskVersion = $this->disk->version(AddonType::Module, $folder);
            if ($diskVersion !== null && !AddonVersion::equals($diskVersion, (string) $version)) {
                $findings[] = "Module {$name} is {$version} in the database and {$diskVersion} in modules/: "
                    . "run module:upgrade {$name} if the code is newer.";
            }
        }

        $themes = $records->themes;
        sort($themes, SORT_STRING | SORT_FLAG_CASE);
        foreach ($themes as $theme) {
            if ($this->disk->find(AddonType::Theme, $theme) === null) {
                $findings[] = "Theme {$theme} is used by a site but not in themes/.";
            }
        }
        return $findings;
    }
}
