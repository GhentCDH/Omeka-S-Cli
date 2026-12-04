<?php
namespace OSC\Omeka;

use InvalidArgumentException;
use Laminas\ServiceManager\ServiceManager;
use Omeka\Api\Exception\NotFoundException;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Site\Theme\Theme;
use OSC\Addon\ThemeSettingDefaults;
use OSC\Helper\Config\SiteConfig;

/**
 * Omeka S sites through the internal API, with the adapter's pitfalls handled in one place:
 * - updates are always partial: a full update resets every omitted key, which deletes the site's
 *   pages and item sets and empties its navigation;
 * - o:site_permission replaces the whole list, so one permission is changed by read, merge, write;
 * - the default site is the global setting `default_site`, not a site field;
 * - a theme's settings (`theme_settings_<theme>`) are only stored when its admin form is saved, so
 *   seedThemeSettings() stores the theme's ini defaults when a site gets a theme.
 *
 * Callers must run with an elevated identity (OmekaContext::installedInstance() elevates): private
 * sites are invisible to an anonymous identity, and writes need ACL rights.
 */
class SiteApi
{
    /** Site permission roles known to Omeka S (Omeka\Entity\SitePermission). */
    public const ROLES = ['viewer', 'editor', 'admin'];

    private ServiceManager $serviceLocator;

    public function __construct(OmekaInstance $instance)
    {
        $this->serviceLocator = $instance->getServiceManager();
    }

    /**
     * @return SiteRepresentation[] All sites, by id
     */
    public function getSites(): array
    {
        return $this->api()->search('sites', ['sort_by' => 'id', 'sort_order' => 'asc'])->getContent();
    }

    /**
     * Find a site by id or slug. A slug may consist of digits only, so a value of digits is tried both
     * as an id and as a slug; when those are two different sites, the value is ambiguous.
     *
     * @throws InvalidArgumentException If the value is one site's id and another site's slug
     */
    public function findSite(string $idOrSlug): ?SiteRepresentation
    {
        $bySlug = $this->findSiteBySlug($idOrSlug);
        if (!ctype_digit($idOrSlug)) {
            return $bySlug;
        }
        try {
            $byId = $this->api()->read('sites', (int) $idOrSlug)->getContent();
        } catch (NotFoundException) {
            return $bySlug;
        }
        if ($bySlug && $bySlug->id() !== $byId->id()) {
            throw new InvalidArgumentException(
                "'{$idOrSlug}' is ambiguous: it is the id of site '{$byId->slug()}' and the slug of site "
                . "{$bySlug->id()}. Use site '{$byId->slug()}' or site {$bySlug->id()} instead."
            );
        }
        return $byId;
    }

    public function findSiteBySlug(string $slug): ?SiteRepresentation
    {
        $sites = $this->api()->search('sites', ['slug' => $slug])->getContent();
        return $sites[0] ?? null;
    }

    /** The first site (by id) whose title matches, ignoring case. */
    public function findSiteByTitle(string $title): ?SiteRepresentation
    {
        foreach ($this->getSites() as $site) {
            if (strcasecmp($site->title(), $title) === 0) {
                return $site;
            }
        }
        return null;
    }

    /**
     * Create a site. Omeka makes the creating identity a site admin; with an explicit owner that entry
     * is replaced by one for the owner (o:site_permission replaces the list).
     *
     * @param SiteConfig $config  The site fields
     * @param int|null   $ownerId User id of the owner (default: the creating identity)
     */
    public function create(SiteConfig $config, ?int $ownerId = null): SiteRepresentation
    {
        $data = $config->toApiPayload();
        if ($ownerId !== null) {
            $data['o:owner'] = ['o:id' => $ownerId];
            $data['o:site_permission'] = [['o:user' => ['o:id' => $ownerId], 'o:role' => 'admin']];
        }
        return $this->api()->create('sites', $data)->getContent();
    }

    /**
     * Update the given o:* fields only; every other field, page and permission is left untouched.
     */
    public function update(SiteRepresentation $site, array $data): SiteRepresentation
    {
        return $this->api()->update('sites', $site->id(), $data, [], ['isPartial' => true])->getContent();
    }

    /** Delete a site, and clear default_site when it pointed at it. */
    public function delete(SiteRepresentation $site): void
    {
        $id = $site->id();
        $this->api()->delete('sites', $id);
        if ($this->getDefaultSiteId() === $id) {
            $this->setDefaultSite(null);
        }
    }

    /**
     * @return array<int, array{user: \Omeka\Api\Representation\UserRepresentation, role: string}>
     */
    public function getPermissions(SiteRepresentation $site): array
    {
        $permissions = [];
        foreach ($site->sitePermissions() as $permission) {
            $permissions[] = ['user' => $permission->user(), 'role' => $permission->role()];
        }
        return $permissions;
    }

    /**
     * @return array<string,string> Lower-cased user email => role
     */
    public function getPermissionMap(SiteRepresentation $site): array
    {
        $map = [];
        foreach ($this->getPermissions($site) as $permission) {
            $map[strtolower($permission['user']->email())] = $permission['role'];
        }
        return $map;
    }

    /** Give a user a role on the site (add the permission, or change its role), keeping the others. */
    public function setPermission(SiteRepresentation $site, int $userId, string $role): SiteRepresentation
    {
        $list = [];
        $found = false;
        foreach ($this->getPermissions($site) as $permission) {
            $id = $permission['user']->id();
            if ($id === $userId) {
                $permission['role'] = $role;
                $found = true;
            }
            $list[] = ['o:user' => ['o:id' => $id], 'o:role' => $permission['role']];
        }
        if (!$found) {
            $list[] = ['o:user' => ['o:id' => $userId], 'o:role' => $role];
        }
        return $this->update($site, ['o:site_permission' => $list]);
    }

    /** Remove a user's permission on the site, keeping the others. */
    public function removePermission(SiteRepresentation $site, int $userId): SiteRepresentation
    {
        $list = [];
        foreach ($this->getPermissions($site) as $permission) {
            if ($permission['user']->id() !== $userId) {
                $list[] = ['o:user' => ['o:id' => $permission['user']->id()], 'o:role' => $permission['role']];
            }
        }
        return $this->update($site, ['o:site_permission' => $list]);
    }

    /**
     * Store the theme's declared defaults (its theme.ini `attributes.value`s) as the site's settings for
     * that theme, unless the site already has settings for it: an existing setting is never overwritten.
     *
     * @return bool Whether the defaults were stored
     */
    public function seedThemeSettings(SiteRepresentation $site, Theme $theme): bool
    {
        // the service is shared: target it on every call
        $siteSettings = $this->serviceLocator->get('Omeka\Settings\Site');
        $siteSettings->setTargetId($site->id());
        if ($siteSettings->get($theme->getSettingsKey()) !== null) {
            return false;
        }
        $defaults = ThemeSettingDefaults::fromConfigSpec($theme->getConfigSpec());
        if (!$defaults) {
            return false;
        }
        $siteSettings->set($theme->getSettingsKey(), $defaults);
        return true;
    }

    public function getDefaultSiteId(): ?int
    {
        $id = $this->settings()->get('default_site');
        return is_numeric($id) ? (int) $id : null;
    }

    /** Make a site the default site, or clear the default with null. */
    public function setDefaultSite(?int $siteId): void
    {
        if ($siteId === null) {
            $this->settings()->delete('default_site');
            return;
        }
        // the admin settings form stores the id as a string
        $this->settings()->set('default_site', (string) $siteId);
    }

    private function api(): ApiManager
    {
        return $this->serviceLocator->get('Omeka\ApiManager');
    }

    private function settings()
    {
        return $this->serviceLocator->get('Omeka\Settings');
    }
}
