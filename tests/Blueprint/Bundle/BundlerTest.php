<?php
namespace Tests\Blueprint\Bundle;

use Closure;
use Exception;
use LogicException;
use OSC\Addon\AddonIni;
use OSC\Addon\AddonType;
use OSC\Addon\AddonVersion;
use OSC\Addon\ModuleNamespace;
use OSC\Blueprint\Blueprint;
use OSC\Blueprint\BlueprintLoader;
use OSC\Blueprint\BlueprintValidator;
use OSC\Blueprint\Bundle\Bundler;
use OSC\Blueprint\Bundle\MediaExtension;
use OSC\Blueprint\Bundle\VocabularyFormat;
use OSC\Blueprint\SelfContainedCheck;
use OSC\Blueprint\SourceFields;
use OSC\Downloader\AddonResolver;
use OSC\Downloader\ResolvedAddon;
use OSC\Downloader\ZipDownloader;
use OSC\Helper\Path;
use OSC\Helper\ResourceFetcher;
use OSC\Manager\AbstractManager;
use OSC\Exceptions\OfflineException;
use OSC\Helper\Offline;
use OSC\Manager\Result;
use OSC\Omeka\OmekaDotOrgApi;
use OSC\Repository\Module\ModuleDetails;
use OSC\Repository\Module\ModuleVersion;
use OSC\Repository\RepositoryInterface;
use OSC\Repository\Theme\ThemeDetails;
use OSC\Repository\Theme\ThemeVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZipArchive;

#[CoversClass(Bundler::class)]
#[UsesClass(Offline::class)]
#[UsesClass(OfflineException::class)]
#[UsesClass(MediaExtension::class)]
#[UsesClass(Blueprint::class)]
#[UsesClass(BlueprintLoader::class)]
#[UsesClass(BlueprintValidator::class)]
#[UsesClass(ModuleNamespace::class)]
#[UsesClass(VocabularyFormat::class)]
#[UsesClass(SelfContainedCheck::class)]
#[UsesClass(SourceFields::class)]
#[UsesClass(AddonResolver::class)]
#[UsesClass(ResolvedAddon::class)]
#[UsesClass(ZipDownloader::class)]
#[UsesClass(Path::class)]
#[UsesClass(ResourceFetcher::class)]
#[UsesClass(\OSC\Source\CliSourceResolver::class)]
#[UsesClass(\OSC\Addon\AddonReference::class)]
#[UsesClass(AddonVersion::class)]
#[UsesClass(AddonIni::class)]
#[UsesClass(AddonType::class)]
#[UsesClass(OmekaDotOrgApi::class)]
#[UsesClass(Result::class)]
#[UsesClass(ModuleDetails::class)]
#[UsesClass(ModuleVersion::class)]
#[UsesClass(ThemeDetails::class)]
#[UsesClass(ThemeVersion::class)]
class BundlerTest extends TestCase
{
    private const CORE_URL = 'https://github.com/omeka/omeka-s/releases/download/v4.1.1/omeka-s-4.1.1.zip';

    private string $dir;

    /** @var string[] Every source the fake download was asked for */
    private array $downloads = [];

    /** @var array<string,string[]> The request headers of each download, by source */
    private array $headers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/bp_bundler_' . uniqid();
        mkdir("{$this->dir}/fixtures", 0777, true);
        mkdir("{$this->dir}/out");
        $this->downloads = [];
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Path::removeFolder($this->dir);
    }

    private function zip(string $name, array $entries): string
    {
        $path = "{$this->dir}/fixtures/{$name}";
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        foreach ($entries as $entry => $content) {
            $zip->addFromString($entry, $content);
        }
        $zip->close();
        return $path;
    }

    private function moduleZip(string $namespace, string $version): string
    {
        return $this->zip("{$namespace}-{$version}.zip", [
            "{$namespace}/config/module.ini" => "[info]\nversion = \"{$version}\"\nomeka_version_constraint = \"^4.0\"\n",
            "{$namespace}/Module.php" => "<?php\nnamespace {$namespace};\n",
        ]);
    }

    private function themeZip(string $folder, string $label, string $version): string
    {
        return $this->zip("{$folder}.zip", [
            "{$folder}/config/theme.ini" => "[info]\nname = \"{$label}\"\nversion = \"{$version}\"\nomeka_version_constraint = \"^4.0\"\n",
        ]);
    }

    /** @param list<ModuleDetails|ThemeDetails> $repository */
    private function resolver(string $kind, array $repository): AddonResolver
    {
        $manager = $this->createMock(AbstractManager::class);
        $manager->method('find')->willReturnCallback(function (string $id) use ($repository) {
            foreach ($repository as $details) {
                if (strcasecmp($details->getDirname(), $id) === 0) {
                    return new Result($details, $this->createMock(RepositoryInterface::class));
                }
            }
            return null;
        });
        return new AddonResolver($manager, AddonType::from($kind));
    }

    /**
     * A bundler over a repository with Common 1.0.0 and the freedom theme, whose downloads come from
     * $remote (url => [content, content type]) or are local copies.
     */
    private function bundler(array $remote = [], ?Closure $latest = null): Bundler
    {
        $common = $this->moduleZip('Common', '1.0.0');
        $freedom = $this->themeZip('freedom-v1.0.7', 'Freedom', '1.0.7');
        $remote += [self::CORE_URL => ['core zip', 'application/zip']];

        return new Bundler(
            $this->resolver('module', [new ModuleDetails('Common', 'Common', '1.0.0', [
                '1.0.0' => new ModuleVersion('1.0.0', '2024-01-01', $common, '^4.0'),
            ])]),
            $this->resolver('theme', [new ThemeDetails('Freedom', 'freedom', '1.0.7', [
                '1.0.7' => new ThemeVersion('1.0.7', '2024-01-01', $freedom, '^4.0'),
            ])]),
            $latest ?? fn() => throw new LogicException('the latest Omeka S version must not be looked up'),
            function (string $source, string $target, array $headers = []) use ($remote): ?string {
                $this->downloads[] = $source;
                $this->headers[$source] = $headers;
                if (isset($remote[$source])) {
                    file_put_contents($target, $remote[$source][0]);
                    return $remote[$source][1];
                }
                if (is_file($source)) {
                    copy($source, $target);
                    return null;
                }
                throw new Exception("not found: {$source}");
            },
        );
    }

    private function bundled(string $out = 'out'): array
    {
        return json_decode(file_get_contents("{$this->dir}/{$out}/blueprint.json"), true, 512, JSON_THROW_ON_ERROR);
    }

    /** The full example: every kind of source, a renamed theme referenced by a site, two clashing files. */
    private function fullBlueprint(): Blueprint
    {
        return new Blueprint([
            'preferredVersions' => ['omeka' => '4.1.1'],
            'install' => ['title' => 'Demo'],
            'modules' => ['common', ['name' => 'Local', 'source' => $this->moduleZip('Local', '2.0.0'), 'state' => 'install']],
            'themes' => ['default', ['name' => 'Freedom']],
            'vocabularies' => [[
                'prefix' => 'ex', 'namespaceUri' => 'https://example.org/ns#', 'label' => 'Ex',
                'source' => 'https://example.org/ex.ttl',
            ]],
            'resourceTemplates' => [['source' => 'https://example.org/templates/book']],
            'files' => [
                ['source' => 'https://example.org/a/logo.png', 'destination' => 'files/a.png'],
                ['source' => 'https://example.org/b/logo.png', 'destination' => 'files/b.png'],
            ],
            'sites' => [['title' => 'Demo', 'slug' => 'demo', 'theme' => 'Freedom']],
            'settings' => ['installation_title' => 'Demo'],
        ]);
    }

    private function fullRemote(): array
    {
        return [
            'https://example.org/ex.ttl' => ['@prefix ex: <https://example.org/ns#> .', 'text/turtle'],
            'https://example.org/templates/book' => ['{"o:label": "Book"}', 'application/json'],
            'https://example.org/a/logo.png' => ['png-a', 'image/png'],
            'https://example.org/b/logo.png' => ['png-b', 'image/png'],
        ];
    }

    public function testBundlesEverySourceAndRewritesItRelative(): void
    {
        $warnings = $this->bundler($this->fullRemote())->bundle($this->fullBlueprint(), "{$this->dir}/out");
        $json = $this->bundled();

        $this->assertSame(BlueprintValidator::SCHEMA_ID, $json['$schema']);
        // spec v0.2.0 (#23): the bundle writes install.source, never the deprecated extension key
        $this->assertSame(['title' => 'Demo', 'source' => './core/omeka-s-4.1.1.zip'], $json['install']);
        $this->assertArrayNotHasKey('x-omeka-s-cli', $json);
        $this->assertContains(self::CORE_URL, $this->downloads);
        $this->assertEquals([
            ['name' => 'Common', 'version' => '1.0.0', 'source' => './modules/Common-1.0.0.zip'],
            ['name' => 'Local', 'source' => './modules/Local-2.0.0.zip', 'state' => 'install', 'version' => '2.0.0'],
        ], $json['modules']);
        $this->assertEquals(['default', ['name' => 'freedom', 'version' => '1.0.7', 'source' => './themes/freedom-1.0.7.zip']], $json['themes']);
        $this->assertSame('freedom', $json['sites'][0]['theme']);
        $this->assertSame('./vocabularies/ex.ttl', $json['vocabularies'][0]['source']);
        $this->assertSame('turtle', $json['vocabularies'][0]['format']);
        $this->assertSame('./resource-templates/book.json', $json['resourceTemplates'][0]['source']);
        $this->assertSame(['./files/logo.png', './files/logo-2.png'], array_column($json['files'], 'source'));
        $this->assertSame(['installation_title' => 'Demo'], $json['settings']);
        foreach (['core/omeka-s-4.1.1.zip', 'modules/Common-1.0.0.zip', 'modules/Local-2.0.0.zip', 'themes/freedom-1.0.7.zip',
                  'vocabularies/ex.ttl', 'resource-templates/book.json', 'files/logo.png', 'files/logo-2.png'] as $file) {
            $this->assertFileExists("{$this->dir}/out/{$file}");
        }
        $this->assertSame('png-b', file_get_contents("{$this->dir}/out/files/logo-2.png"));
        $this->assertContains("modules[0] 'common': renamed to 'Common', its folder name", $warnings);
        $this->assertContains("themes[1] 'Freedom': renamed to 'freedom', its folder name", $warnings);
    }

    public function testTheBundleIsSelfContainedAndValid(): void
    {
        $this->bundler($this->fullRemote())->bundle($this->fullBlueprint(), "{$this->dir}/out");

        $loader = new BlueprintLoader(null, null, true);
        $bundled = $loader->load("{$this->dir}/out/blueprint.json");

        $this->assertSame([], $loader->takeViolations());
        $this->assertSame([], SelfContainedCheck::violations($bundled, true));
        // the schema checks the bundle as written (relative sources); the loaded blueprint holds resolved
        // (absolute) sources, which only the checks beyond the schema see
        $validator = new BlueprintValidator(BlueprintValidator::bundledSchemaPath());
        $written = json_decode(file_get_contents("{$this->dir}/out/blueprint.json"), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([], $validator->validateBlueprint($written));
        $this->assertSame([], $validator->validateResolved($bundled->toArray()));
    }

    public function testRebundlingABundleIsStable(): void
    {
        $this->bundler($this->fullRemote())->bundle($this->fullBlueprint(), "{$this->dir}/out");
        mkdir("{$this->dir}/again");

        $first = (new BlueprintLoader())->load("{$this->dir}/out/blueprint.json");
        $this->bundler()->bundle($first, "{$this->dir}/again");

        $this->assertEquals($this->bundled('out'), $this->bundled('again'));
    }

    public function testOfflineABlueprintWithoutAnOmekaVersionAsksForOne(): void
    {
        Offline::setEnabled(true);
        try {
            $this->bundler([], fn() => '4.1.1')->bundle(new Blueprint([]), "{$this->dir}/out");
            $this->fail('bundle() should not look up the latest Omeka S version offline');
        } catch (OfflineException $e) {
            $this->assertStringContainsString('Set preferredVersions.omeka in the blueprint', $e->getMessage());
        } finally {
            Offline::setEnabled(false);
        }
    }

    public function testPinsTheLatestOmekaVersionWhenTheBlueprintHasNone(): void
    {
        $this->bundler([], fn() => '4.1.1')->bundle(new Blueprint(['modules' => ['Common']]), "{$this->dir}/out");

        $this->assertSame('4.1.1', $this->bundled()['preferredVersions']['omeka']);
    }

    /** A blueprint with only the given content keys, pinned to Omeka S 4.1.1. */
    private function contentBlueprint(array $data): Blueprint
    {
        return new Blueprint(['preferredVersions' => ['omeka' => '4.1.1']] + $data);
    }

    public function testExtensionItemsAndMediaAreBundled(): void
    {
        $item = "{$this->dir}/fixtures/a.jsonld";
        file_put_contents($item, '{"dcterms:title": [{"type": "literal", "@value": "A"}]}');
        $png = "{$this->dir}/fixtures/a.png";
        file_put_contents($png, 'png');

        $this->bundler(['https://example.org/sets/paintings.jsonld' => ['{"o:title": "P"}', 'application/ld+json']])
            ->bundle($this->contentBlueprint(['x-omeka-s-cli' => [
                'itemSets' => [['source' => 'https://example.org/sets/paintings.jsonld', 'title' => 'Paintings']],
                'items' => [['source' => $item, 'title' => 'A', 'media' => [
                    ['ingester' => 'upload', 'source' => $png, 'title' => 'Front'],
                    ['ingester' => 'iiif', 'source' => 'https://example.org/iiif/info.json'],
                ]]],
            ]]), "{$this->dir}/out");

        $bundled = $this->bundled()['x-omeka-s-cli'];
        $this->assertSame('./item-sets/paintings.jsonld', $bundled['itemSets'][0]['source']);
        $this->assertSame('Paintings', $bundled['itemSets'][0]['title']);
        $this->assertSame('./items/a.jsonld', $bundled['items'][0]['source']);
        $this->assertSame(['ingester' => 'upload', 'source' => './media/a.png', 'title' => 'Front'], $bundled['items'][0]['media'][0]);
        $this->assertSame('https://example.org/iiif/info.json', $bundled['items'][0]['media'][1]['source']);
        $this->assertFileExists("{$this->dir}/out/items/a.jsonld");
        $this->assertSame('png', file_get_contents("{$this->dir}/out/media/a.png"));
        $this->assertSame('{"o:title": "P"}', file_get_contents("{$this->dir}/out/item-sets/paintings.jsonld"));
    }

    public function testSharedSourceEntriesAndTheirMediaAreBundled(): void
    {
        // spec v0.2.0 (#14): itemSets[].source and items[].source to item-sets/ and items/, their media to media/
        $item = "{$this->dir}/fixtures/harbour.jsonld";
        file_put_contents($item, '{"dcterms:title": [{"type": "literal", "@value": "Harbour"}]}');
        $png = "{$this->dir}/fixtures/harbour.png";
        file_put_contents($png, 'png');

        $this->bundler(['https://example.org/sets/photographs.jsonld' => ['{"o:title": "P"}', 'application/ld+json']])
            ->bundle($this->contentBlueprint([
                'itemSets' => [['source' => 'https://example.org/sets/photographs.jsonld', 'title' => 'Photographs']],
                'items' => [['source' => $item, 'sites' => ['collections'], 'media' => [
                    ['url' => $png, 'title' => 'Photograph'],
                    ['url' => 'https://example.org/link.jpg'],
                ]]],
            ]), "{$this->dir}/out");

        $bundled = $this->bundled();
        $this->assertSame(['source' => './item-sets/photographs.jsonld', 'title' => 'Photographs'], $bundled['itemSets'][0]);
        $this->assertSame('./items/harbour.jsonld', $bundled['items'][0]['source']);
        $this->assertSame(['collections'], $bundled['items'][0]['sites']);
        $this->assertSame(['url' => './media/harbour.png', 'title' => 'Photograph'], $bundled['items'][0]['media'][0]);
        $this->assertSame('https://example.org/link.jpg', $bundled['items'][0]['media'][1]['url']);
        $this->assertFileExists("{$this->dir}/out/items/harbour.jsonld");
        $this->assertSame('png', file_get_contents("{$this->dir}/out/media/harbour.png"));
        $this->assertSame('{"o:title": "P"}', file_get_contents("{$this->dir}/out/item-sets/photographs.jsonld"));
    }

    public function testRelativeSimpleMediaIsBundled(): void
    {
        $png = "{$this->dir}/fixtures/m.png";
        file_put_contents($png, 'png');

        $this->bundler()->bundle($this->contentBlueprint([
            'items' => [['title' => 'Sketch', 'media' => [['type' => 'url', 'url' => $png, 'title' => 'Scan']]]],
        ]), "{$this->dir}/out");

        $this->assertSame(['type' => 'url', 'url' => './media/m.png', 'title' => 'Scan'], $this->bundled()['items'][0]['media'][0]);
        $this->assertFileExists("{$this->dir}/out/media/m.png");
    }

    public function testARelativeSimpleMediaOfARemoteBlueprintIsBundled(): void
    {
        // the loader resolved ./media/a.png of https://example.org/bp/blueprint.json to a URL and recorded it as a file
        $url = 'https://example.org/bp/media/a.png';
        $blueprint = new Blueprint(
            ['preferredVersions' => ['omeka' => '4.1.1'], 'items' => [['title' => 'S', 'media' => [['url' => $url]]]]],
            [$url]
        );

        $this->bundler([$url => ['png', 'image/png']])->bundle($blueprint, "{$this->dir}/out");

        $this->assertSame('./media/a.png', $this->bundled()['items'][0]['media'][0]['url']);
        $this->assertSame('png', file_get_contents("{$this->dir}/out/media/a.png"));
    }

    public function testATitleOnlyEntryBundlesOnlyItsMedia(): void
    {
        $png = "{$this->dir}/fixtures/m.png";
        file_put_contents($png, 'png');

        $this->bundler()->bundle($this->contentBlueprint(['x-omeka-s-cli' => ['items' => [
            ['title' => 'Market square', 'itemSets' => ['Postcards'], 'media' => [['ingester' => 'upload', 'source' => $png]]],
        ]]]), "{$this->dir}/out");

        $this->assertSame(
            ['title' => 'Market square', 'itemSets' => ['Postcards'], 'media' => [['ingester' => 'upload', 'source' => './media/m.png']]],
            $this->bundled()['x-omeka-s-cli']['items'][0]
        );
        $this->assertSame([self::CORE_URL, $png], $this->downloads);
    }

    public function testLinkMediaAreLeftAlone(): void
    {
        $item = "{$this->dir}/fixtures/a.jsonld";
        file_put_contents($item, '{}');
        $media = [
            ['ingester' => 'youtube', 'source' => 'https://youtu.be/abc', 'start' => '30'],
            ['ingester' => 'html', 'source' => '<p>x</p>'],
            ['ingester' => 'url', 'source' => 'https://example.org/a.jpg'],
        ];

        $this->bundler()->bundle($this->contentBlueprint([
            'items' => [['title' => 'S', 'media' => [['type' => 'url', 'url' => 'https://example.org/b.jpg']]]],
            'x-omeka-s-cli' => ['items' => [['source' => $item, 'media' => $media]]],
        ]), "{$this->dir}/out");

        $bundled = $this->bundled();
        $this->assertSame($media, $bundled['x-omeka-s-cli']['items'][0]['media']);
        $this->assertSame('https://example.org/b.jpg', $bundled['items'][0]['media'][0]['url']);
        $this->assertSame([self::CORE_URL, $item], $this->downloads);
        $this->assertDirectoryDoesNotExist("{$this->dir}/out/media");
    }

    public function testMediaWithoutExtensionGetsOneFromTheContentType(): void
    {
        $item = "{$this->dir}/fixtures/a.jsonld";
        file_put_contents($item, '{}');

        $warnings = $this->bundler([
            'https://example.org/image?id=3' => ['jpeg', 'image/jpeg; charset=binary'],
            'https://example.org/blob' => ['bytes', 'application/octet-stream'],
        ])->bundle($this->contentBlueprint(['x-omeka-s-cli' => ['items' => [['source' => $item, 'media' => [
            ['ingester' => 'upload', 'source' => 'https://example.org/image?id=3'],
            ['ingester' => 'upload', 'source' => 'https://example.org/blob'],
        ]]]]]), "{$this->dir}/out");

        $media = $this->bundled()['x-omeka-s-cli']['items'][0]['media'];
        $this->assertSame('./media/image.jpg', $media[0]['source']);
        $this->assertSame('jpeg', file_get_contents("{$this->dir}/out/media/image.jpg"));
        $this->assertSame('./media/blob', $media[1]['source']);
        $this->assertContains('x-omeka-s-cli.items[0].media[1]: no file extension; Omeka may reject the file', $warnings);
        $this->assertFileDoesNotExist("{$this->dir}/out/.media.download");
    }

    public function testRejectsADevCore(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage("preferredVersions.omeka is 'dev'");
        $this->bundler()->bundle(new Blueprint(['preferredVersions' => ['omeka' => 'dev']]), "{$this->dir}/out");
    }

    public static function gitSources(): array
    {
        return [
            'github shorthand' => ['gh:omeka-s-modules/CustomVocab'],
            'github url'       => ['https://github.com/omeka-s-modules/CustomVocab'],
            'git url'          => ['https://github.com/omeka-s-modules/CustomVocab.git'],
        ];
    }

    #[DataProvider('gitSources')]
    public function testAGitSourceIsRefusedBeforeAnythingIsDownloaded(string $source): void
    {
        try {
            $this->bundler()->bundle(new Blueprint([
                'preferredVersions' => ['omeka' => '4.1.1'],
                'modules' => ['Common', ['name' => 'CustomVocab', 'source' => $source]],
            ]), "{$this->dir}/out");
            $this->fail('a git source must be refused');
        } catch (Exception $e) {
            $this->assertSame(
                "modules[1] 'CustomVocab': a git source can't be bundled; a bundle holds release ZIPs. "
                . 'Point source to a release ZIP (URL or path).',
                $e->getMessage()
            );
        }
        $this->assertSame([], $this->downloads);
    }

    public function testAnUnparseableSourceNamesTheEntry(): void
    {
        $this->expectException(Exception::class);
        // a loaded blueprint holds resolved sources only: gl: without a path is none (nor a git repository)
        $this->expectExceptionMessage("modules[1] 'Foo': 'gl:group/foo' is not a resolved source: an absolute path or an http(s) URL.");
        $this->bundler()->bundle(new Blueprint([
            'preferredVersions' => ['omeka' => '4.1.1'],
            'modules' => ['Common', ['name' => 'Foo', 'source' => 'gl:group/foo']],
        ]), "{$this->dir}/out");
    }

    /** A module release ZIP whose single folder is $folder. */
    private function releaseZip(string $file, string $folder, string $namespace, string $version, string $constraint = '^4.0'): string
    {
        return $this->zip($file, [
            "{$folder}/config/module.ini" => "[info]\nversion = \"{$version}\"\nomeka_version_constraint = \"{$constraint}\"\n",
            "{$folder}/Module.php" => "<?php\nnamespace {$namespace};\n",
        ]);
    }

    /** Bundle a blueprint with only these modules and themes into out/. */
    private function bundleAddons(array $modules, array $themes = [], bool $allowIncompatible = false): array
    {
        return $this->bundler()->bundle(new Blueprint([
            'preferredVersions' => ['omeka' => '4.1.1'],
            'modules' => $modules,
            'themes' => $themes,
        ]), "{$this->dir}/out", $allowIncompatible);
    }

    public function testCopiesTheReleaseZipUnchanged(): void
    {
        $zip = $this->releaseZip('foo-release.zip', 'release-1.2.0', 'Foo', '1.2.0');

        $warnings = $this->bundleAddons([['name' => 'foo', 'source' => $zip]]);

        $this->assertSame(
            ['name' => 'Foo', 'source' => './modules/Foo-1.2.0.zip', 'version' => '1.2.0'],
            $this->bundled()['modules'][0]
        );
        $this->assertSame(sha1_file($zip), sha1_file("{$this->dir}/out/modules/Foo-1.2.0.zip"));
        $this->assertContains($zip, $this->downloads);
        $this->assertSame(["modules[0] 'foo': renamed to 'Foo', its folder name"], $warnings);
    }

    public function testRejectsAModuleWhoseNamespaceIsNotTheName(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage("modules[0] 'Bar': Module.php declares namespace 'Foo', but the blueprint name is 'Bar'");
        $this->bundleAddons([['name' => 'Bar', 'source' => $this->releaseZip('foo.zip', 'Foo', 'Foo', '1.2.0')]]);
    }

    public function testRejectsAModuleWithoutNamespace(): void
    {
        $zip = $this->zip('foo.zip', ['Foo/config/module.ini' => "[info]\nversion = \"1.0.0\"\n"]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("modules[0] 'Foo': no namespace found in Module.php");
        $this->bundleAddons([['name' => 'Foo', 'source' => $zip]]);
    }

    public function testRejectsAnIncompatibleAddonUnlessAllowed(): void
    {
        $zip = $this->releaseZip('foo.zip', 'Foo', 'Foo', '1.2.0', '^5.0');

        $warnings = $this->bundleAddons([['name' => 'Foo', 'source' => $zip]], [], true);
        $this->assertSame(["modules[0] 'Foo': requires Omeka S ^5.0, but the bundle targets 4.1.1"], $warnings);

        Path::removeFolder("{$this->dir}/out");
        mkdir("{$this->dir}/out");
        $this->expectException(Exception::class);
        $this->expectExceptionMessage("modules[0] 'Foo': requires Omeka S ^5.0, but the bundle targets 4.1.1; use --allow-incompatible to bundle it anyway");
        $this->bundleAddons([['name' => 'Foo', 'source' => $zip]]);
    }

    public function testAZipWinsOverAPinnedVersion(): void
    {
        $zip = $this->releaseZip('foo.zip', 'Foo', 'Foo', '1.2.0');

        $warnings = $this->bundleAddons([['name' => 'Foo', 'source' => $zip, 'version' => '1.0.0']]);

        $this->assertSame('1.2.0', $this->bundled()['modules'][0]['version']);
        $this->assertSame(["modules[0] 'Foo': version 1.0.0 is pinned, but the ZIP contains 1.2.0; the ZIP wins"], $warnings);
    }

    public function testARepositoryThemeUsesTheRepositoryFolderName(): void
    {
        $this->bundleAddons([], ['Freedom']);

        $this->assertSame(['name' => 'freedom', 'version' => '1.0.7', 'source' => './themes/freedom-1.0.7.zip'], $this->bundled()['themes'][0]);
    }

    public function testASourcedThemeKeepsTheBlueprintName(): void
    {
        $warnings = $this->bundleAddons([], [['name' => 'my-theme', 'source' => $this->themeZip('whatever-1.0', 'My Theme', '1.0')]]);

        $this->assertSame('./themes/my-theme-1.0.zip', $this->bundled()['themes'][0]['source']);
        $this->assertSame([], $warnings);
    }

    public function testErrorsAboutTheZipNameItsSource(): void
    {
        $notAZip = "{$this->dir}/fixtures/broken.zip";
        file_put_contents($notAZip, 'not a zip');
        $noIni = $this->zip('no-ini.zip', ['x/readme.txt' => 'hi']);
        $cases = [
            "modules[0] 'Foo': {$notAZip} is not a ZIP archive" => $notAZip,
            "modules[0] 'Foo': no config/module.ini found in {$noIni}" => $noIni,
        ];
        foreach ($cases as $message => $source) {
            try {
                $this->bundleAddons([['name' => 'Foo', 'source' => $source]]);
                $this->fail("'{$message}' must be refused");
            } catch (Exception $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function testNoAddonDownloadIsLeftBehindOnError(): void
    {
        $notAZip = "{$this->dir}/fixtures/broken.zip";
        file_put_contents($notAZip, 'not a zip');
        $cases = [
            'is not a ZIP archive' => $notAZip,
            "declares namespace 'Foo'" => $this->releaseZip('foo.zip', 'Foo', 'Foo', '1.2.0'),
        ];
        foreach ($cases as $message => $source) {
            try {
                $this->bundleAddons([['name' => 'Bar', 'source' => $source]]);
                $this->fail("'{$message}' must be refused");
            } catch (Exception $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
            $this->assertFileDoesNotExist("{$this->dir}/out/.addon.download");
            $this->assertDirectoryDoesNotExist("{$this->dir}/out/modules");
        }
    }

    public function testAnAddonInsideAVendorFolderIsNotTheModule(): void
    {
        // the nested module comes first in the archive, but the module is its parent folder
        $zip = $this->zip('foo.zip', [
            'Foo/vendor/x/config/module.ini' => "[info]\nversion = \"9.9.9\"\n",
            'Foo/vendor/x/Module.php' => "<?php\nnamespace X;\n",
            'Foo/config/module.ini' => "[info]\nversion = \"1.2.0\"\nomeka_version_constraint = \"^4.0\"\n",
            'Foo/Module.php' => "<?php\nnamespace Foo;\n",
        ]);

        $this->bundleAddons([['name' => 'Foo', 'source' => $zip]]);

        $this->assertSame(['name' => 'Foo', 'source' => './modules/Foo-1.2.0.zip', 'version' => '1.2.0'], $this->bundled()['modules'][0]);
    }

    public function testAZipWithoutTopFolderIsBundled(): void
    {
        $zip = $this->zip('flat.zip', [
            'config/module.ini' => "[info]\nversion = \"1.0.0\"\nomeka_version_constraint = \"^4.0\"\n",
            'Module.php' => "<?php\nnamespace Foo;\n",
        ]);

        $this->bundleAddons([['name' => 'Foo', 'source' => $zip]]);

        $this->assertSame('./modules/Foo-1.0.0.zip', $this->bundled()['modules'][0]['source']);
        $this->assertSame(sha1_file($zip), sha1_file("{$this->dir}/out/modules/Foo-1.0.0.zip"));
    }

    public function testALookAlikeFolderIsNotTheIni(): void
    {
        $zip = $this->zip('foo.zip', ['Fooconfig/module.ini' => "[info]\nversion = \"1.0.0\"\n"]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("modules[0] 'Foo': no config/module.ini found in {$zip}");
        $this->bundleAddons([['name' => 'Foo', 'source' => $zip]]);
    }

    public function testAThemeWithoutIniIsRefused(): void
    {
        $zip = $this->zip('x.zip', ['x/readme.txt' => 'hi']);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("themes[0] 'x': no config/theme.ini found in {$zip}");
        $this->bundleAddons([], [['name' => 'x', 'source' => $zip]]);
    }

    public function testAnIniWithoutVersionIsRefused(): void
    {
        $zip = $this->zip('foo.zip', ['Foo/config/module.ini' => "[info]\nname = \"Foo\"\n", 'Foo/Module.php' => "<?php\nnamespace Foo;\n"]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("modules[0] 'Foo': config/module.ini has no version");
        $this->bundleAddons([['name' => 'Foo', 'source' => $zip]]);
    }

    public function testABrokenIniNamesTheParseError(): void
    {
        $zip = $this->zip('foo.zip', ['Foo/config/module.ini' => "[info\n", 'Foo/Module.php' => "<?php\nnamespace Foo;\n"]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("modules[0] 'Foo': config/module.ini is not a valid ini file: syntax error");
        $this->bundleAddons([['name' => 'Foo', 'source' => $zip]]);
    }

    public function testAnEncryptedZipIsRefused(): void
    {
        if (!method_exists(ZipArchive::class, 'setEncryptionName')) {
            $this->markTestSkipped('libzip has no encryption support');
        }
        $path = "{$this->dir}/fixtures/encrypted.zip";
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('Foo/config/module.ini', "[info]\nversion = \"1.0.0\"\n");
        $zip->setEncryptionName('Foo/config/module.ini', ZipArchive::EM_AES_256, 'secret');
        $zip->close();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("modules[0] 'Foo': could not unpack {$path}");
        $this->bundleAddons([['name' => 'Foo', 'source' => $path]]);
    }

    public function testNoTempFolderIsLeftBehind(): void
    {
        $before = glob(sys_get_temp_dir() . '/omeka-s-cli.*') ?: [];

        $this->bundleAddons([['name' => 'Foo', 'source' => $this->releaseZip('foo.zip', 'Foo', 'Foo', '1.2.0')]]);
        $this->assertSame($before, glob(sys_get_temp_dir() . '/omeka-s-cli.*') ?: []);

        Path::removeFolder("{$this->dir}/out");
        mkdir("{$this->dir}/out");
        try {
            $this->bundleAddons([['name' => 'Bar', 'source' => $this->releaseZip('foo.zip', 'Foo', 'Foo', '1.2.0')]]);
            $this->fail('the namespace mismatch must be refused');
        } catch (Exception $e) {
            $this->assertStringContainsString("declares namespace 'Foo'", $e->getMessage());
        }
        $this->assertSame($before, glob(sys_get_temp_dir() . '/omeka-s-cli.*') ?: []);
    }

    public function testErrorsNameTheEntry(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage("modules[1] 'Nope': Could not find module 'Nope' in any repository.");
        $this->bundler()->bundle(new Blueprint([
            'preferredVersions' => ['omeka' => '4.1.1'],
            'modules' => ['Common', 'Nope'],
        ]), "{$this->dir}/out");
    }

    public function testEmptyObjectsStayObjects(): void
    {
        $this->bundler()->bundle(new Blueprint(['preferredVersions' => ['omeka' => '4.1.1'], 'settings' => [], 'meta' => []]), "{$this->dir}/out");

        $raw = file_get_contents("{$this->dir}/out/blueprint.json");
        $this->assertStringContainsString('"settings": {}', $raw);
        $this->assertStringContainsString('"meta": {}', $raw);
    }

    public function testAnExistingInstallSourceIsCopied(): void
    {
        $core = $this->zip('my-core.zip', ['omeka-s/application/Module.php' => '<?php']);
        $this->bundler()->bundle(new Blueprint([
            'preferredVersions' => ['omeka' => '4.1.1'],
            'x-omeka-s-cli' => ['install' => ['source' => $core], 'other' => 'kept'],
        ]), "{$this->dir}/out");

        // the deprecated key moves to install.source; the rest of x-omeka-s-cli stays
        $this->assertSame(['source' => './core/my-core.zip'], $this->bundled()['install']);
        $this->assertSame(['other' => 'kept'], $this->bundled()['x-omeka-s-cli']);
        $this->assertNotContains(self::CORE_URL, $this->downloads);
    }

    public function testInstallSourceIsCopied(): void
    {
        $core = $this->zip('my-core.zip', ['omeka-s/application/Module.php' => '<?php']);
        $this->bundler()->bundle(new Blueprint([
            'preferredVersions' => ['omeka' => '4.1.1'],
            'install' => ['title' => 'Demo', 'source' => $core],
        ]), "{$this->dir}/out");

        $this->assertSame(['title' => 'Demo', 'source' => './core/my-core.zip'], $this->bundled()['install']);
        $this->assertNotContains(self::CORE_URL, $this->downloads);
    }

    public function testAnExplicitVocabularyFormatIsKept(): void
    {
        $this->bundler(['https://example.org/v' => ['<rdf/>', 'text/plain']])->bundle(new Blueprint([
            'preferredVersions' => ['omeka' => '4.1.1'],
            'vocabularies' => [['prefix' => 'v', 'namespaceUri' => 'https://example.org/v#', 'label' => 'V',
                                'source' => 'https://example.org/v', 'format' => 'rdfxml']],
        ]), "{$this->dir}/out");

        $vocabulary = $this->bundled()['vocabularies'][0];
        $this->assertSame('rdfxml', $vocabulary['format']);
        $this->assertSame('./vocabularies/v.rdf', $vocabulary['source']);
    }

    private function vocabularyBlueprint(string $source): Blueprint
    {
        return new Blueprint([
            'preferredVersions' => ['omeka' => '4.1.1'],
            'vocabularies' => [['prefix' => 'ex', 'namespaceUri' => 'https://example.org/ns#', 'label' => 'Ex', 'source' => $source]],
        ]);
    }

    public function testVocabulariesAreRequestedAsRdf(): void
    {
        $this->bundler(['https://example.org/ns' => ['<rdf/>', 'application/rdf+xml']])
            ->bundle($this->vocabularyBlueprint('https://example.org/ns'), "{$this->dir}/out");

        $accept = implode("\n", $this->headers['https://example.org/ns'] ?? []);
        $this->assertStringContainsString('Accept: text/turtle', $accept);
        $this->assertStringContainsString('application/rdf+xml', $accept);
    }

    public function testAVocabularyServedAsHtmlIsRefused(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage("vocabularies[0] 'ex': https://example.org/ns returned an HTML page, not RDF");
        $this->bundler(['https://example.org/ns' => ['<html></html>', 'text/html']])
            ->bundle($this->vocabularyBlueprint('https://example.org/ns'), "{$this->dir}/out");
    }

    public function testAnUndetectedVocabularyFormatStaysUndetectedWhenRebundled(): void
    {
        $this->bundler(['https://example.org/ns' => ['@prefix ex: <https://example.org/ns#> .', 'text/plain']])
            ->bundle($this->vocabularyBlueprint('https://example.org/ns'), "{$this->dir}/out");
        mkdir("{$this->dir}/again");
        $this->bundler()->bundle((new BlueprintLoader())->load("{$this->dir}/out/blueprint.json"), "{$this->dir}/again");

        $this->assertArrayNotHasKey('format', $this->bundled('out')['vocabularies'][0]);
        $this->assertEquals($this->bundled('out'), $this->bundled('again'));
    }
}
