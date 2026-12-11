<?php
namespace OSC\Blueprint;

use OSC\Source\Location;
use Exception;
use InvalidArgumentException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use OSC\Cache;
use OSC\Helper\Config\ItemImportConfig;
use OSC\Helper\Config\SiteConfig;
use OSC\Helper\ResourceFetcher;
use OSC\Helper\UrlCredentials;
use OSC\Source\SourceForm;
use Throwable;

/**
 * Validate a blueprint (or a standalone partial list) against the canonical JSON schema, and check
 * referential integrity that a schema alone cannot express (an item referencing an undeclared item
 * set, a site permission referencing an undeclared user).
 *
 * The schema is fetched from the shared `omeka-s-blueprints` project (see SCHEMA_SOURCE) and cached
 * for 24h under `$HOME/.cache/omeka-s-cli`. When the fetch fails (offline, network error, GitHub
 * down) it transparently falls back to a copy at `assets/blueprints/blueprint-schema.json`. That copy
 * is not committed: it is downloaded on demand (see `scripts/fetch-blueprint-schema.php`) — by the test
 * bootstrap and by the PHAR build, which bundles it — so the tool keeps working offline and inside
 * the PHAR while still preferring the latest schema whenever the network is available.
 *
 * Structural validation uses opis/json-schema. If that library is somehow unavailable the structural
 * pass is skipped (with no error) and only the referential checks run, so the tool still works.
 */
class BlueprintValidator implements DocumentValidator
{
    /**
     * The id the schema is registered under, so its `$ref`s and the `#/$defs/...` lookups resolve: the
     * floating v0 id, whatever exact release SCHEMA_SOURCE pins (that file declares its own versioned
     * `$id`; the registration id wins).
     */
    public const SCHEMA_ID = 'https://omeka-s-contrib.github.io/omeka-s-blueprints/schema/v0/blueprint-schema.json';

    /**
     * Where the schema is downloaded from: an exact release, never the floating major, so a new spec
     * release cannot change what a shipped CLI accepts. Bump it on purpose, in a CLI release.
     */
    public const SCHEMA_SOURCE = 'https://omeka-s-contrib.github.io/omeka-s-blueprints/schema/v0.2.0/blueprint-schema.json';

    /** Resolved schema content (from the source or its cache); false until resolved, null when unavailable */
    private string|false|null $schemaContent = false;

    /** partial type => the schema $def it maps to */
    private const PARTIAL_DEFS = [
        'modules'            => 'moduleList',
        'themes'             => 'themeList',
        'files'              => 'fileList',
        'vocabularies'       => 'vocabularyList',
        'resourceTemplates'  => 'resourceTemplateList',
        'resource-templates' => 'resourceTemplateList',
        'settings'           => 'settings',
        'users'              => 'userList',
        'sites'              => 'siteList',
        'items'              => 'itemList',
        'itemSets'           => 'itemSetList',
        'item-sets'          => 'itemSetList',
    ];

    /** @var string[] Advisories of the last validateBlueprint(), see takeWarnings() */
    private array $warnings = [];

    /**
     * Build a validator that loads the schema from the given source.
     *
     * @param string $schemaSource Where to load the schema from. Defaults to the shared repo URL
     *                             (SCHEMA_SOURCE); may be overridden with a local path (e.g. in tests) —
     *                             ResourceFetcher handles both. URL sources are cached for 24h; local
     *                             sources are read fresh (uncached).
     */
    public function __construct(private string $schemaSource = self::SCHEMA_SOURCE)
    {
    }

    /**
     * Validate a blueprint given as written, without imports to follow (the schema and the checks it
     * cannot express). A loaded blueprint is validated in two steps instead: each document as written
     * while loading (BlueprintLoader with this validator), then validateResolved() on the result,
     * because a loaded blueprint's sources are already resolved (absolute paths the schema rejects).
     *
     * @return string[] Human-readable error messages; empty when valid. Advisories that do not make
     *                  the blueprint invalid are kept for takeWarnings().
     */
    public function validateBlueprint(array $blueprint): array
    {
        return array_merge($this->validateDocument($blueprint, null), $this->validateResolved($blueprint));
    }

    /** Validate one document as written against the schema (see DocumentValidator). */
    public function validateDocument(mixed $data, ?string $type): array
    {
        if ($type === null) {
            return $this->validateAgainst($data, self::SCHEMA_ID);
        }
        return $this->validatePartial($data, $type);
    }

    /**
     * The checks a schema cannot express, on the loaded (import-resolved) blueprint: an item that
     * refers to an undeclared item set, a site permission for an undeclared user, the CLI's extension
     * entries. Not the schema: the loader validated every document as written.
     *
     * @return string[] Error messages; advisories are kept for takeWarnings()
     */
    public function validateResolved(array $blueprint): array
    {
        $this->warnings = [];
        return array_merge($this->referentialErrors($blueprint), $this->extensionErrors($blueprint));
    }

    /**
     * The advisories of the last validateBlueprint() (e.g. an item set the blueprint does not declare),
     * cleared on read.
     *
     * @return string[]
     */
    public function takeWarnings(): array
    {
        $warnings = $this->warnings;
        $this->warnings = [];
        return $warnings;
    }

    /**
     * Validate a standalone partial (a list, or the settings value).
     *
     * @param mixed  $data
     * @param string $type
     * @return string[] Error messages; empty when valid
     * @throws Exception When the partial type is unknown
     */
    public function validatePartial(mixed $data, string $type): array
    {
        $def = self::PARTIAL_DEFS[$type] ?? null;
        if ($def === null) {
            $known = implode(', ', array_keys(self::PARTIAL_DEFS));
            throw new Exception("Unknown partial type '{$type}'. Known types: {$known}.");
        }
        return $this->validateAgainst($data, self::SCHEMA_ID . '#/$defs/' . $def);
    }

    /** The schema copy shipped with the CLI (also inside the PHAR): the offline fallback. */
    public static function bundledSchemaPath(): string
    {
        return dirname(__DIR__, 2) . '/assets/blueprints/blueprint-schema.json';
    }

    public function schemaFile(): string
    {
        return self::bundledSchemaPath();
    }

    /**
     * Bust the cached schema so the next validation re-downloads it (used by `--refresh`). Mirrors
     * AbstractRepository::refresh(). A no-op for local (uncached) sources.
     */
    public function refresh(): void
    {
        Cache::getCache()->delete($this->cacheKey());
        $this->schemaContent = false;
    }

    /** Cache key for the current schema source (avoids PSR-16 reserved chars by hashing). */
    private function cacheKey(): string
    {
        return 'blueprint-schema-' . hash('sha256', $this->schemaSource);
    }

    /**
     * Load the schema JSON from the configured source, or null when it cannot be obtained (the caller
     * then falls back to the bundled file). URL sources are cached for 24h; local sources are read
     * fresh. The result is memoized so validateBlueprint() reads the source at most once per instance.
     *
     * @return string|null Raw schema JSON, or null when unavailable (offline, network/parse error)
     */
    private function fetchSchema(): ?string
    {
        if ($this->schemaContent !== false) {
            return $this->schemaContent;
        }

        try {
            $location = Location::fromResolved($this->schemaSource);
        } catch (Throwable) {
            return $this->schemaContent = null;
        }
        $isUrl = $location->isRemote();
        $cache = Cache::getCache();
        $cacheKey = $this->cacheKey();

        if ($isUrl) {
            $cached = $cache->get($cacheKey);
            if (is_string($cached)) {
                return $this->schemaContent = $cached;
            }
        }

        try {
            $content = ResourceFetcher::fetch($location);
            // reject non-JSON before caching or handing it to opis
            json_decode($content, false, 512, JSON_THROW_ON_ERROR);
            if ($isUrl) {
                $cache->set($cacheKey, $content);
            }
            return $this->schemaContent = $content;
        } catch (Throwable) {
            return $this->schemaContent = null;
        }
    }

    /**
     * Run structural (JSON-schema) validation.
     *
     * @param mixed  $data
     * @param string $schemaId Schema id, optionally with a `#/$defs/...` fragment
     * @return string[]
     */
    private function validateAgainst(mixed $data, string $schemaId): array
    {
        if (!class_exists(Validator::class)) {
            return [];
        }

        $validator = new Validator();

        $schema = $this->fetchSchema();
        if ($schema !== null) {
            // schema fetched from the shared repo (or served from its 24h cache)
            $validator->resolver()->registerRaw($schema, self::SCHEMA_ID);
        } elseif (is_readable($this->schemaFile())) {
            // offline / fetch failed: fall back to the bundled copy
            $validator->resolver()->registerFile(self::SCHEMA_ID, $this->schemaFile());
        } else {
            return [];
        }

        // opis operates on native JSON values (stdClass objects), not associative arrays
        $native = json_decode(json_encode($data));
        $result = $validator->validate($native, $schemaId);
        if ($result->isValid()) {
            return [];
        }

        $byPath = [];
        foreach ((new ErrorFormatter())->format($result->error()) as $pointer => $messages) {
            // opis percent-encodes the pointer (`/sites/0/%24import`): show and read the keys as written
            $byPath[implode('/', array_map('rawurldecode', explode('/', (string) $pointer)))] = (array) $messages;
        }
        $errors = [];
        foreach (self::withReadableSourceErrors($byPath, $data) as $path => $messages) {
            $where = $path === '' ? '/' : $path;
            foreach ($messages as $message) {
                $errors[] = "{$where}: {$message}";
            }
        }
        return $errors;
    }

    /**
     * A source the schema rejects because it has no form (an absolute path, another scheme, ...) gets
     * one error that says why (SourceForm::rejection(), on the value as written) in place of a pattern
     * error per form; the other branches its entry then fails (an `$import` entry, a bare module or
     * theme name, a content entry with a `source`) are noise, and go.
     *
     * @param array<string,string[]> $byPath JSON pointer => messages
     * @return array<string,string[]>
     */
    private static function withReadableSourceErrors(array $byPath, mixed $data): array
    {
        foreach (array_keys($byPath) as $path) {
            $value = self::valueAt($data, $path);
            $rejection = is_string($value) && preg_match('#/(source|url|\$import)$#', (string) $path) === 1
                ? SourceForm::rejection($value)
                : null;
            if ($rejection === null) {
                continue;
            }
            $byPath[$path] = ["'" . UrlCredentials::redact($value) . "' {$rejection}"];
            // the alternatives of the entries around it: an `$import` entry, a bare module/theme name, a
            // content entry with fields only (which takes no `source`)
            $field = str_replace(['~1', '~0'], ['/', '~'], substr((string) $path, strrpos((string) $path, '/') + 1));
            $noise = [
                'The required properties ($import) are missing',
                'The required properties (source) are missing',
                'The data (object) must match the type: string',
                "Additional object properties are not allowed: {$field}",
            ];
            foreach ($byPath as $other => $messages) {
                if ($other !== $path && str_starts_with((string) $path, $other . '/')) {
                    $byPath[$other] = array_values(array_filter($messages, fn(string $message) => !in_array($message, $noise, true)
                        // an `$import` entry is a reference: what the entry kinds require does not apply
                        && !($field === '$import' && str_starts_with($message, 'The required properties ('))));
                }
            }
        }
        return array_filter($byPath);
    }

    /** The value at a JSON pointer inside $data (decoded as arrays), or null. */
    private static function valueAt(mixed $data, string $pointer): mixed
    {
        if ($pointer === '') {
            return $data;
        }
        foreach (array_slice(explode('/', $pointer), 1) as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
            if (!is_array($data) || !array_key_exists($segment, $data)) {
                return null;
            }
            $data = $data[$segment];
        }
        return $data;
    }

    /**
     * The shape of the CLI's item and item-set entries (x-omeka-s-cli.items / .itemSets), which the
     * shared schema does not cover: each must be a valid ItemImportConfig, and an item set has no media.
     *
     * @return string[]
     */
    private function extensionErrors(array $blueprint): array
    {
        if (!array_key_exists('x-omeka-s-cli', $blueprint)) {
            return [];
        }
        // the shared schema accepts any value under an x- key
        $extension = $blueprint['x-omeka-s-cli'];
        if (!is_array($extension) || ($extension !== [] && array_is_list($extension))) {
            return ['x-omeka-s-cli must be an object.'];
        }
        $errors = [];
        foreach (['items' => SourceFields::EXTENSION_ITEMS, 'itemSets' => SourceFields::EXTENSION_ITEM_SETS] as $key => $label) {
            if (!array_key_exists($key, $extension)) {
                continue;
            }
            $entries = $extension[$key];
            if (!is_array($entries) || !array_is_list($entries)) {
                $errors[] = "{$label} must be a list.";
                continue;
            }
            foreach ($entries as $i => $entry) {
                if ($key === 'itemSets' && is_array($entry)) {
                    $extra = array_values(array_intersect(['media', 'itemSets', 'sites'], array_keys($entry)));
                    if ($extra) {
                        $errors[] = "{$label}[{$i}]: item sets have no " . match ($extra[0]) {
                            'itemSets' => 'item sets', default => $extra[0],
                        } . '.';
                        continue;
                    }
                }
                try {
                    // onError is the deploy's, not the import's (see OnError)
                    ItemImportConfig::fromArray(OnError::split(is_array($entry) ? $entry : [])[1]);
                } catch (InvalidArgumentException $e) {
                    $errors[] = "{$label}[{$i}]: {$e->getMessage()}";
                }
            }
        }
        return $errors;
    }

    /**
     * An item names an item set the blueprint does not declare. Not an error: it may already exist in
     * the instance (the shared format allows that). If it does not, deploy fails the item, or skips it
     * when the item says `"onError": "skip"`.
     */
    private function warnUndeclaredItemSet(string $where, string $title): void
    {
        $this->warnings[] = "{$where}: item set '{$title}' is not declared in the blueprint; it must already exist in the instance.";
    }

    /**
     * Referential-integrity checks that the schema cannot express.
     *
     * @param array $blueprint
     * @return string[]
     */
    private function referentialErrors(array $blueprint): array
    {
        $errors = [];

        // an item set may be a simple one or a CLI entry with a title
        $itemSetTitles = array_merge(
            $this->titlesLower($blueprint['itemSets'] ?? []),
            $this->titlesLower(is_array($blueprint['x-omeka-s-cli'] ?? null) && is_array($blueprint['x-omeka-s-cli']['itemSets'] ?? null) ? $blueprint['x-omeka-s-cli']['itemSets'] : [])
        );
        foreach (($blueprint['items'] ?? []) as $i => $item) {
            if (!is_array($item)) {
                continue;
            }
            foreach (($item['itemSets'] ?? []) as $title) {
                if (!in_array(strtolower((string) $title), $itemSetTitles, true)) {
                    $this->warnUndeclaredItemSet("items[{$i}]", (string) $title);
                }
            }
        }
        // a title-only CLI item names its item sets the same way
        $extensionItems = is_array($blueprint['x-omeka-s-cli'] ?? null) ? ($blueprint['x-omeka-s-cli']['items'] ?? []) : [];
        foreach (is_array($extensionItems) ? $extensionItems : [] as $i => $item) {
            foreach (is_array($item) && is_array($item['itemSets'] ?? null) ? $item['itemSets'] : [] as $title) {
                if (is_string($title) && !in_array(strtolower($title), $itemSetTitles, true)) {
                    $this->warnUndeclaredItemSet(SourceFields::EXTENSION_ITEMS . "[{$i}]", $title);
                }
            }
        }

        // a permission may name a blueprint user or the install admin (who exists once core is installed)
        $userEmails = [];
        foreach (($blueprint['users'] ?? []) as $user) {
            if (is_array($user) && isset($user['email'])) {
                $userEmails[] = strtolower($user['email']);
            }
        }
        $adminEmail = $blueprint['install']['admin']['email'] ?? null;
        if (is_string($adminEmail)) {
            $userEmails[] = strtolower($adminEmail);
        }

        // 'default' ships with the core, so it is always declared
        $themeNames = [strtolower(SiteConfig::DEFAULT_THEME)];
        foreach (($blueprint['themes'] ?? []) as $theme) {
            $name = is_string($theme) ? $theme : (is_array($theme) ? ($theme['name'] ?? null) : null);
            if (is_string($name)) {
                $themeNames[] = strtolower($name);
            }
        }

        foreach ($this->sites($blueprint) as $s => $site) {
            $label = $site['title'] ?? $site['slug'] ?? $s;
            $slug = $site['slug'] ?? null;
            if (is_string($slug) && !SiteConfig::isValidSlug($slug)) {
                $errors[] = "site '{$label}': invalid slug '{$slug}' (only letters, digits, '_' and '-' are allowed).";
            }
            $theme = $site['theme'] ?? null;
            if (is_string($theme) && !in_array(strtolower($theme), $themeNames, true)) {
                $errors[] = "site '{$label}': theme '{$theme}' is not declared in themes.";
            }
            foreach (($site['permissions'] ?? []) as $permission) {
                $user = strtolower((string) ($permission['user'] ?? ''));
                if ($user !== '' && !in_array($user, $userEmails, true)) {
                    $errors[] = "site '{$label}': permission references unknown user '{$permission['user']}'.";
                }
            }
        }

        return $errors;
    }

    /**
     * @return array<int, array> The blueprint's sites
     */
    private function sites(array $blueprint): array
    {
        return is_array($blueprint['sites'] ?? null) ? $blueprint['sites'] : [];
    }

    /**
     * @return string[] Lower-cased titles of the given item-set list
     */
    private function titlesLower(array $itemSets): array
    {
        $titles = [];
        foreach ($itemSets as $itemSet) {
            if (is_array($itemSet) && isset($itemSet['title']) && is_string($itemSet['title'])) {
                $titles[] = strtolower($itemSet['title']);
            }
        }
        return $titles;
    }
}
