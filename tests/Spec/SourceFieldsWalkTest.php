<?php
namespace Tests\Spec;

use OSC\Addon\AddonVersion;
use OSC\Blueprint\Blueprint;
use OSC\Blueprint\BlueprintLoader;
use OSC\Blueprint\BlueprintValidator;
use OSC\Blueprint\SourceFields;
use OSC\Helper\Path;
use OSC\Helper\UrlCredentials;
use OSC\Source\CliSourceResolver;
use OSC\Source\Document;
use OSC\Source\DocumentSourceResolver;
use OSC\Source\HttpUrl;
use OSC\Source\LocalPath;
use OSC\Source\Location;
use OSC\Source\SourceForm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The schema's source fields (docs/schema.md, "How a consumer finds the source fields": the walk over
 * `x-blueprint-reference`) are exactly the ones the CLI resolves: SourceFields for `source`/`url`
 * fields, the loader for `$import`.
 */
#[CoversClass(SourceFields::class)]
#[UsesClass(Blueprint::class)]
#[UsesClass(BlueprintLoader::class)]
#[UsesClass(BlueprintValidator::class)]
#[UsesClass(AddonVersion::class)]
#[UsesClass(CliSourceResolver::class)]
#[UsesClass(Document::class)]
#[UsesClass(DocumentSourceResolver::class)]
#[UsesClass(HttpUrl::class)]
#[UsesClass(LocalPath::class)]
#[UsesClass(Location::class)]
#[UsesClass(Path::class)]
#[UsesClass(SourceForm::class)]
#[UsesClass(UrlCredentials::class)]
class SourceFieldsWalkTest extends TestCase
{
    private const ANNOTATION = 'x-blueprint-reference';

    /** The list in the spec's own test (tests/source-fields.test.mjs at the pinned release). */
    private const SPEC_LIST = [
        'files[].$import=resource', 'files[].source=resource',
        'install.source=resource',
        'itemSets[].$import=resource', 'itemSets[].source=resource',
        'items[].$import=resource', 'items[].media[].url=resource', 'items[].source=resource',
        'modules[].$import=resource', 'modules[].source=addon',
        'resourceTemplates[].$import=resource', 'resourceTemplates[].source=resource',
        'settings[].$import=resource',
        'sites[].$import=resource',
        'themes[].$import=resource', 'themes[].source=addon',
        'users[].$import=resource',
        'vocabularies[].$import=resource', 'vocabularies[].source=resource',
    ];

    public function testTheWalkOverThePinnedSchemaFindsTheSpecList(): void
    {
        $this->assertSame(self::SPEC_LIST, self::walk());
    }

    public function testTheSourceFieldsAreTheOnesTheSchemaAnnotates(): void
    {
        $fromSchema = array_values(array_filter(self::walk(), fn(string $entry) => !str_contains($entry, '$import=')));

        $declared = [];
        foreach (SourceFields::lists() as $list => $fields) {
            if (str_starts_with($list, 'x-')) {
                continue; // the CLI's own extension
            }
            foreach ($fields as $field => $kind) {
                $declared[] = "{$list}[].{$field}=" . (SourceFields::isAddon($kind) ? 'addon' : 'resource');
            }
        }
        foreach (SourceFields::objects() as $object => $fields) {
            if (str_starts_with($object, 'x-')) {
                continue;
            }
            foreach ($fields as $field => $kind) {
                $declared[] = "{$object}.{$field}=" . (SourceFields::isAddon($kind) ? 'addon' : 'resource');
            }
        }
        sort($declared);

        $this->assertSame($fromSchema, $declared);
    }

    /** @return array<string,array{string}> every `<key>[].$import` the schema annotates */
    public static function importLists(): array
    {
        $cases = [];
        foreach (self::walk() as $entry) {
            if (preg_match('/\A(\w+)\[\]\.\$import=/', $entry, $m) === 1) {
                $cases[$m[1]] = [$m[1]];
            }
        }
        return $cases;
    }

    /** The loader follows an `$import` wherever the schema allows one (it splices the imported entries in place). */
    #[DataProvider('importLists')]
    public function testTheLoaderFollowsAnImportIn(string $key): void
    {
        $entry = match ($key) {
            'settings' => ['installation_title' => 'Imported'],
            'files' => ['source' => './a.php', 'destination' => 'config/a.php'],
            'modules', 'themes' => ['name' => 'Imported'],
            'users' => ['email' => 'imported@example.org'],
            'sites' => ['title' => 'Imported', 'slug' => 'imported'],
            'vocabularies' => ['namespaceUri' => 'https://example.org/ns#', 'prefix' => 'ex', 'label' => 'Ex', 'source' => './ex.ttl'],
            'resourceTemplates' => ['label' => 'Imported', 'source' => './t.json'],
            default => ['title' => 'Imported'],
        };
        $dir = realpath(sys_get_temp_dir()) . '/osc-walk-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            file_put_contents("{$dir}/blueprint.json", json_encode([$key => [['$import' => './part.json']]]));
            file_put_contents("{$dir}/part.json", json_encode([$entry]));

            $loaded = (new BlueprintLoader())->load("{$dir}/blueprint.json")->toArray()[$key];
        } finally {
            Path::removeFolder($dir);
        }

        if ($key === 'settings') {
            $this->assertSame($entry, $loaded);
        } else {
            $this->assertCount(1, $loaded);
            $this->assertArrayNotHasKey('$import', $loaded[0]);
        }
    }

    /**
     * The walk of docs/schema.md over the pinned schema file: `properties` adds `.name`, `items` adds
     * `[]`, `anyOf`/`oneOf`/`allOf` keep the path; local `$ref`s are followed (with the keywords next
     * to them), a definition already on the path is skipped, and a node annotated on itself or on its
     * `$ref` target stops the walk. An unknown annotation value fails.
     *
     * @return string[] Sorted "<path>=<annotation>"
     */
    private static function walk(): array
    {
        $schema = json_decode(file_get_contents((new BlueprintValidator())->schemaFile()), true, 512, JSON_THROW_ON_ERROR);
        $defs = $schema['$defs'] ?? [];
        $found = [];
        $visit = function (mixed $node, string $path, array $visited) use (&$visit, &$found, $defs): void {
            if (!is_array($node)) {
                return;
            }
            if (isset($node[self::ANNOTATION])) {
                $found[] = self::found($path, $node[self::ANNOTATION]);
                return;
            }
            if (isset($node['$ref']) && preg_match('#\A\#/\$defs/(.+)\z#', $node['$ref'], $m) === 1 && !in_array($m[1], $visited, true)) {
                $target = $defs[$m[1]] ?? null;
                if (isset($target[self::ANNOTATION])) {
                    $found[] = self::found($path, $target[self::ANNOTATION]);
                    return;
                }
                $visit($target, $path, [...$visited, $m[1]]);
            }
            foreach (['oneOf', 'anyOf', 'allOf'] as $keyword) {
                foreach ($node[$keyword] ?? [] as $branch) {
                    $visit($branch, $path, $visited);
                }
            }
            foreach ($node['properties'] ?? [] as $name => $child) {
                $visit($child, $path === '' ? $name : "{$path}.{$name}", $visited);
            }
            if (isset($node['items']) && is_array($node['items'])) {
                $visit($node['items'], "{$path}[]", $visited);
            }
        };
        $visit(['properties' => $schema['properties']], '', []);
        $found = array_values(array_unique($found));
        sort($found);
        return $found;
    }

    private static function found(string $path, mixed $annotation): string
    {
        if (!in_array($annotation, ['resource', 'addon'], true)) {
            throw new RuntimeException("Unknown x-blueprint-reference value at {$path}: " . json_encode($annotation));
        }
        return "{$path}={$annotation}";
    }
}
