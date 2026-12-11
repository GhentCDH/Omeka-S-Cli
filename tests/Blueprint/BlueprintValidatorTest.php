<?php
namespace Tests\Blueprint;

use OSC\Blueprint\BlueprintValidator;
use OSC\Blueprint\OnError;
use OSC\Helper\Config\ItemImportConfig;
use OSC\Helper\Config\MediaConfig;
use OSC\Helper\Config\SiteConfig;
use OSC\Resource\PortableJsonLd;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BlueprintValidator::class)]
#[UsesClass(OnError::class)]
#[UsesClass(SiteConfig::class)]
#[UsesClass(ItemImportConfig::class)]
#[UsesClass(MediaConfig::class)]
#[UsesClass(PortableJsonLd::class)]
class BlueprintValidatorTest extends TestCase
{
    /**
     * A validator bound to the bundled schema file instead of the remote URL, so the test suite
     * exercises the fetch/registerRaw path without ever hitting the network. ResourceFetcher reads
     * local paths directly and local sources are not cached, so this always sees the current schema.
     */
    private function validator(): BlueprintValidator
    {
        return new BlueprintValidator((new BlueprintValidator())->schemaFile());
    }

    public function testBundledSchemaFileExists(): void
    {
        // guards the bundled-schema path so a box/layout change can't silently break validation
        $this->assertFileExists((new BlueprintValidator())->schemaFile());
    }

    public function testSchemaSourceIsAnExactRelease(): void
    {
        // a floating tag (v0) would let a new spec release change what a shipped CLI accepts
        $this->assertMatchesRegularExpression('#/schema/v\d+\.\d+\.\d+/blueprint-schema\.json$#', BlueprintValidator::SCHEMA_SOURCE);
    }

    public function testValidatesAgainstASchemaThatDeclaresAnExactReleaseId(): void
    {
        // an exact release declares its own $id (…/schema/v0.2.0/…), not the floating one
        $schema = json_decode(file_get_contents((new BlueprintValidator())->schemaFile()), true);
        $schema['$id'] = 'https://example.org/schema/v9.9.9/blueprint-schema.json';
        $file = tempnam(sys_get_temp_dir(), 'osc-schema-');
        file_put_contents($file, json_encode($schema));
        try {
            $validator = new BlueprintValidator($file);
            $this->assertSame([], $validator->validatePartial(['Common'], 'modules'));
            $this->assertNotSame([], $validator->validatePartial([['nme' => 'Common']], 'modules'));
        } finally {
            unlink($file);
        }
    }

    public function testAcceptsAValidBlueprint(): void
    {
        $blueprint = [
            'meta' => ['title' => 'Test'],
            'modules' => [
                'Common',
                ['name' => 'AdvancedSearch', 'state' => 'activate', 'version' => '3.4.51'],
                ['name' => 'Log', 'state' => 'download'],
            ],
            'themes' => ['default'],
            'vocabularies' => [
                ['prefix' => 'schema', 'namespaceUri' => 'https://schema.org/', 'label' => 'schema.org', 'source' => 'https://schema.org/x.rdf'],
            ],
            'settings' => ['installation_title' => 'x'],
            'users' => [['email' => 'a@b.c', 'password' => 'x', 'role' => 'global_admin']],
        ];
        $this->assertSame([], $this->validator()->validateBlueprint($blueprint));
    }

    public function testRejectsAnUnknownModuleState(): void
    {
        $errors = $this->validator()->validateBlueprint([
            'modules' => [['name' => 'X', 'state' => 'frobnicate']],
        ]);
        $this->assertNotEmpty($errors);
    }

    public function testReferentialCheckCatchesUnknownSitePermissionUser(): void
    {
        $errors = $this->validator()->validateBlueprint([
            'users' => [['email' => 'a@b.c', 'password' => 'x']],
            'sites' => [[
                'title' => 'X',
                'permissions' => [['user' => 'ghost@nowhere.org', 'role' => 'admin']],
            ]],
        ]);
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('ghost@nowhere.org', implode("\n", $errors));
    }

    public function testASourceWithoutAFormGetsOneReadableError(): void
    {
        // the v0.2.0 schema rejects it with one pattern error per form plus the entry's $import branch:
        // the CLI says why instead (SourceForm::rejection())
        $validator = $this->validator();

        $this->assertSame(
            ["/files/0/source: '/tmp/a.php' is an absolute path; use a path relative to the file that declares it, or a URL"],
            $validator->validateDocument(['files' => [['source' => '/tmp/a.php', 'destination' => 'config/a.php']]], null)
        );
        $this->assertSame(
            ["/modules/0/source: 'php://input' starts with a URI scheme; only http(s)://, gh:, gl: and git@host: are supported"
                . " (a relative path that starts like one needs './')"],
            $validator->validateDocument(['modules' => [['name' => 'A', 'source' => 'php://input']]], null)
        );
        $this->assertSame(
            ["/items/0/media/0/url: 'C:\\a.png' is an absolute path; use a path relative to the file that declares it, or a URL"],
            $validator->validateDocument(['items' => [['title' => 'T', 'media' => [['url' => 'C:\\a.png']]]]], null)
        );
    }

    public function testAnImportWithoutAFormGetsOneReadableError(): void
    {
        // opis writes the key as %24import in the pointer
        $this->assertSame(
            ["/sites/0/\$import: 'C:\\x.json' is an absolute path; use a path relative to the file that declares it, or a URL"],
            $this->validator()->validateDocument(['sites' => [['$import' => 'C:\\x.json']]], null)
        );
    }

    public function testASharedSourceEntryIsNotToldItsSourceIsNotAllowed(): void
    {
        // the entry also fails the simple-item branch, which takes no source: that is noise
        $this->assertSame(
            ["/items/0/source: 'file:///etc/passwd' starts with a URI scheme; only http(s)://, gh:, gl: and git@host: are supported"
                . " (a relative path that starts like one needs './')"],
            $this->validator()->validateDocument(['items' => [['source' => 'file:///etc/passwd', 'title' => 't']]], null)
        );
    }

    public function testAnotherPropertyOfThatEntryIsStillReported(): void
    {
        $errors = $this->validator()->validateDocument(['items' => [['source' => 'file:///etc/passwd', 'title' => 't', 'bogus' => 1]]], null);

        $this->assertContains('/items/0: Additional object properties are not allowed: source, bogus', $errors);
    }

    public function testAnotherErrorOfTheEntryIsStillReported(): void
    {
        // the schema stops at the entry's first problem (a missing destination comes before its source)
        $errors = $this->validator()->validateDocument(['files' => [['source' => '/tmp/a.php']]], null);

        $this->assertContains('/files/0: The required properties (destination) are missing', $errors);
    }

    public function testASourceItemSetIsDeclaredByItsTitle(): void
    {
        // spec v0.2.0 (#14): a source entry's title lets a simple item name it in itemSets
        $validator = $this->validator();
        $errors = $validator->validateBlueprint([
            'itemSets' => [['source' => './content/photographs.jsonld', 'title' => 'Photographs']],
            'items' => [['title' => 'Street', 'itemSets' => ['photographs']]],
        ]);
        $this->assertSame([], $errors);
        $this->assertSame([], $validator->takeWarnings());
    }

    public function testAnUndeclaredItemSetIsAWarningNotAnError(): void
    {
        // it may already exist in the instance; if not, deploy fails the item (or skips it: onError)
        $validator = $this->validator();
        $errors = $validator->validateBlueprint([
            'itemSets' => [['title' => 'Known']],
            'items' => [['title' => 'Item', 'itemSets' => ['Known', 'Unknown']]],
        ]);
        $this->assertSame([], $errors);
        $this->assertSame(
            ["items[0]: item set 'Unknown' is not declared in the blueprint; it must already exist in the instance."],
            $validator->takeWarnings()
        );
        $this->assertSame([], $validator->takeWarnings());
    }

    public function testWarningsDoNotCarryOverToTheNextValidation(): void
    {
        $validator = $this->validator();
        $validator->validateBlueprint(['items' => [['title' => 'Item', 'itemSets' => ['Unknown']]]]);
        $validator->validateBlueprint(['items' => [['title' => 'Item']]]);
        $this->assertSame([], $validator->takeWarnings());
    }

    public function testAnExtensionEntryTakesOnError(): void
    {
        $errors = $this->validator()->validateBlueprint(['x-omeka-s-cli' => [
            'itemSets' => [['source' => './s.jsonld', 'onError' => 'skip']],
            'items' => [['source' => './a.jsonld', 'onError' => 'fail'], ['title' => 'B', 'onError' => 'skip']],
        ]]);
        $this->assertSame([], $errors);
    }

    public function testAnUnknownOnErrorOnAnExtensionEntryIsReported(): void
    {
        $errors = $this->validator()->validateBlueprint(['x-omeka-s-cli' => ['items' => [
            ['source' => './a.jsonld', 'onError' => 'maybe'],
        ]]]);
        $this->assertSame(["x-omeka-s-cli.items[0]: onError must be 'fail' or 'skip', not 'maybe'."], $errors);
    }

    public function testExtensionItemWithoutSourceOrTitleIsReported(): void
    {
        $errors = $this->validator()->validateBlueprint(['x-omeka-s-cli' => ['items' => [
            ['source' => './a.jsonld'],
            ['title' => 'Title only'],
            ['sites' => ['collections']],
        ]]]);
        $this->assertSame(["x-omeka-s-cli.items[2]: An import entry needs a 'source' (a JSON-LD file) or a 'title'."], $errors);
    }

    public function testATitleOnlyEntryWithAnUnknownItemSetIsAWarning(): void
    {
        $validator = $this->validator();
        $errors = $validator->validateBlueprint([
            'itemSets' => [['title' => 'Postcards']],
            'x-omeka-s-cli' => ['items' => [
                ['title' => 'A', 'itemSets' => ['postcards']],
                ['title' => 'B', 'itemSets' => ['Unknown']],
            ]],
        ]);
        $this->assertSame([], $errors);
        $this->assertSame(
            ["x-omeka-s-cli.items[1]: item set 'Unknown' is not declared in the blueprint; it must already exist in the instance."],
            $validator->takeWarnings()
        );
    }

    public function testAnExtensionItemSetTakesNoItemSetsOrSites(): void
    {
        $errors = $this->validator()->validateBlueprint(['x-omeka-s-cli' => ['itemSets' => [
            ['title' => 'A', 'itemSets' => ['B']],
            ['source' => './s.jsonld', 'sites' => ['collections']],
        ]]]);
        $this->assertSame([
            'x-omeka-s-cli.itemSets[0]: item sets have no item sets.',
            'x-omeka-s-cli.itemSets[1]: item sets have no sites.',
        ], $errors);
    }

    public function testExtensionItemMediaErrorsNameTheEntry(): void
    {
        $errors = $this->validator()->validateBlueprint(['x-omeka-s-cli' => ['items' => [
            ['source' => './a.jsonld', 'media' => [['ingester' => 'upload']]],
        ]]]);
        $this->assertContains("x-omeka-s-cli.items[0]: media[0]: An upload media needs a 'source'.", $errors);
    }

    public function testExtensionItemSetWithMediaIsReported(): void
    {
        $errors = $this->validator()->validateBlueprint(['x-omeka-s-cli' => ['itemSets' => [
            ['source' => './set.jsonld', 'media' => [['ingester' => 'html', 'source' => '<p>x</p>']]],
        ]]]);
        $this->assertContains('x-omeka-s-cli.itemSets[0]: item sets have no media.', $errors);
    }

    public function testExtensionItemsMustBeAList(): void
    {
        $errors = $this->validator()->validateBlueprint(['x-omeka-s-cli' => ['items' => ['source' => './a.jsonld']]]);
        $this->assertContains('x-omeka-s-cli.items must be a list.', $errors);
    }

    public function testSimpleItemMayReferenceAnExtensionItemSetByTitle(): void
    {
        $errors = $this->validator()->validateBlueprint([
            'x-omeka-s-cli' => ['itemSets' => [['source' => './paintings.jsonld', 'title' => 'Paintings']]],
            'items' => [['title' => 'Mona Lisa', 'itemSets' => ['paintings']]],
        ]);
        $this->assertSame([], $errors);
    }

    public function testSimpleItemReferencingAnUntitledExtensionItemSetIsAWarning(): void
    {
        $validator = $this->validator();
        $validator->validateBlueprint([
            'x-omeka-s-cli' => ['itemSets' => [['source' => './paintings.jsonld']]],
            'items' => [['title' => 'Mona Lisa', 'itemSets' => ['Paintings']]],
        ]);
        $this->assertContains(
            "items[0]: item set 'Paintings' is not declared in the blueprint; it must already exist in the instance.",
            $validator->takeWarnings()
        );
    }

    public function testANonObjectExtensionKeyIsReportedNotACrash(): void
    {
        $errors = $this->validator()->validateBlueprint(['x-omeka-s-cli' => 'foo', 'items' => [['title' => 'A', 'itemSets' => ['S']]]]);
        $this->assertContains('x-omeka-s-cli must be an object.', $errors);
    }

    public function testANonStringItemSetTitleIsReportedNotACrash(): void
    {
        $errors = $this->validator()->validateBlueprint(['x-omeka-s-cli' => ['itemSets' => [['source' => './s.jsonld', 'title' => ['x']]]]]);
        $this->assertContains("x-omeka-s-cli.itemSets[0]: An import entry 'title' must be a string.", $errors);
    }

    public function testValidatesAStandaloneModulePartial(): void
    {
        $validator = $this->validator();
        $this->assertSame([], $validator->validatePartial(['Common', ['name' => 'X', 'state' => 'install']], 'modules'));
        $this->assertNotEmpty($validator->validatePartial([['state' => 'install']], 'modules'));
    }

    public function testAddonSourceIsASingleString(): void
    {
        $v = $this->validator();
        $this->assertSame([], $v->validateBlueprint([
            'modules' => [
                ['name' => 'Mapping', 'source' => 'https://example.org/Mapping-2.1.0.zip'],
                ['name' => 'Log', 'source' => 'gh:Daniel-KM/Omeka-S-module-Log', 'version' => '3.4.30'],
            ],
            'themes' => [['name' => 'freedom', 'source' => 'gh:omeka-s-themes/freedom']],
        ]));
        // the pre-v0.1 object form is rejected
        $this->assertNotEmpty($v->validateBlueprint([
            'modules' => [['name' => 'Common', 'source' => ['type' => 'omeka.org', 'slug' => 'Common']]],
        ]));
    }

    public function testValidatesRootFilesAndRejectsUnsafeDestinations(): void
    {
        $v = $this->validator();
        $this->assertSame([], $v->validateBlueprint([
            'files' => [
                ['source' => './cleanurl.config.php', 'destination' => 'config/cleanurl.config.php'],
                ['source' => 'https://example.org/extra.zip', 'destination' => 'modules/X/asset', 'extract' => true],
            ],
        ]));
        foreach (['../config/local.config.php', '/etc/passwd', 'config/../../x'] as $destination) {
            $this->assertNotEmpty(
                $v->validateBlueprint(['files' => [['source' => './x', 'destination' => $destination]]]),
                $destination
            );
        }
        // modules[].assets was replaced by the root files list
        $this->assertNotEmpty($v->validateBlueprint([
            'modules' => [['name' => 'X', 'assets' => [['url' => 'https://example.org/extra.zip', 'destination' => 'asset']]]],
        ]));
    }

    public function testValidatesAStandaloneFilesPartial(): void
    {
        $this->assertSame([], $this->validator()->validatePartial([['source' => './a', 'destination' => 'config/a']], 'files'));
    }

    public function testInstallReplacesSiteOptions(): void
    {
        $v = $this->validator();
        $this->assertSame([], $v->validateBlueprint([
            'install' => ['title' => 'Demo', 'locale' => 'en_US', 'timezone' => 'UTC', 'admin' => ['email' => 'admin@example.com']],
        ]));
        $this->assertNotEmpty($v->validateBlueprint(['siteOptions' => ['title' => 'Demo']]));
    }

    public function testImplementationSpecificKeysLiveUnderTopLevelExtensions(): void
    {
        $v = $this->validator();
        $this->assertSame([], $v->validateBlueprint([
            'x-playground' => ['landingPage' => '/admin', 'login' => ['email' => 'admin@example.com']],
            'x-omeka-s-cli' => ['anything' => true],
            'sites' => [['title' => 'Playground', 'slug' => 'playground', 'theme' => 'default']],
        ]));
        // the former runtime keys and the singular site are no longer top-level keys
        foreach (['landingPage' => '/admin', 'phpConstants' => ['FOO' => true], 'site' => ['title' => 'X']] as $key => $value) {
            $this->assertNotEmpty($v->validateBlueprint([$key => $value]), $key);
        }
        // extensions are top-level only
        $this->assertNotEmpty($v->validateBlueprint(['modules' => [['name' => 'X', 'x-playground' => []]]]));
    }

    public function testRejectsAnEmptyUserRole(): void
    {
        // the shared schema treats `role` as a free, non-empty string (minLength 1) so module-
        // registered roles are allowed; only an empty role is invalid
        $errors = $this->validator()->validateBlueprint([
            'users' => [['email' => 'a@b.c', 'role' => '']],
        ]);
        $this->assertNotEmpty($errors);
    }

    public function testAcceptsANonCoreUserRole(): void
    {
        // a module-registered role (e.g. a guest role) is a valid non-empty string
        $errors = $this->validator()->validateBlueprint([
            'users' => [['email' => 'a@b.c', 'role' => 'guest']],
        ]);
        $this->assertSame([], $errors);
    }

    public function testStrictValidationRejectsUnknownKeys(): void
    {
        $v = $this->validator();
        // unknown top-level key
        $this->assertNotEmpty($v->validateBlueprint(['modulez' => []]));
        // unknown key on a fixed object (user)
        $this->assertNotEmpty($v->validateBlueprint([
            'users' => [['email' => 'a@b.c', 'bogus' => 1]],
        ]));
    }

    public function testVocabularyAcceptsLabelAndCommentProperty(): void
    {
        $errors = $this->validator()->validateBlueprint([
            'vocabularies' => [[
                'prefix' => 'ex',
                'namespaceUri' => 'https://ex.org/',
                'label' => 'Ex',
                'source' => 'https://ex.org/ex.rdf',
                'labelProperty' => 'rdfs:label',
                'commentProperty' => 'rdfs:comment',
            ]],
        ]);
        $this->assertSame([], $errors);
    }

    public function testSettingsMapStillAllowsArbitraryKeys(): void
    {
        // settings is a genuine free-form map and stays open under strict validation
        $errors = $this->validator()->validateBlueprint([
            'settings' => ['any_custom_setting_id' => 'value', 'another' => 3],
        ]);
        $this->assertSame([], $errors);
    }

    public function testFetchesSchemaFromAConfiguredSource(): void
    {
        // pointing the source at the bundled file exercises the fetch + registerRaw branch
        $validator = new BlueprintValidator((new BlueprintValidator())->schemaFile());
        $this->assertSame([], $validator->validateBlueprint(['modules' => ['Common']]));
        // and the schema is still enforced through that branch
        $this->assertNotEmpty($validator->validateBlueprint(['modulez' => []]));
    }

    public function testFallsBackToBundledSchemaWhenSourceIsUnavailable(): void
    {
        // an unreachable source must not break validation: it falls back to the bundled schema
        $validator = new BlueprintValidator('/nonexistent/blueprint-schema.json');
        $this->assertSame([], $validator->validateBlueprint(['modules' => ['Common']]));
        $this->assertNotEmpty($validator->validateBlueprint(['modulez' => []]));
    }

    public function testInstallAdminCountsAsADeclaredUserForSitePermissions(): void
    {
        $errors = $this->validator()->validateBlueprint([
            'install' => ['admin' => ['email' => 'Admin@Example.org']],
            'sites' => [[
                'title' => 'X',
                'permissions' => [['user' => 'admin@example.org', 'role' => 'admin']],
            ]],
        ]);
        $this->assertSame([], $errors);
    }

    public function testRejectsAnInvalidSiteSlug(): void
    {
        $errors = $this->validator()->validateBlueprint([
            'sites' => [['title' => 'X', 'slug' => 'bad slug']],
        ]);
        $this->assertContains("site 'X': invalid slug 'bad slug' (only letters, digits, '_' and '-' are allowed).", $errors);
    }

    public function testRejectsASiteThemeThatIsNotDeclared(): void
    {
        $errors = $this->validator()->validateBlueprint([
            'themes' => ['default'],
            'sites' => [['title' => 'X', 'theme' => 'foundation']],
        ]);
        $this->assertContains("site 'X': theme 'foundation' is not declared in themes.", $errors);
    }

    public function testAcceptsADeclaredSiteThemeInAnyCasing(): void
    {
        $errors = $this->validator()->validateBlueprint([
            'themes' => [['name' => 'foundation']],
            'sites' => [['title' => 'X', 'theme' => 'Foundation']],
        ]);
        $this->assertSame([], $errors);
    }

    public function testTheDefaultThemeIsImplicitlyDeclared(): void
    {
        $errors = $this->validator()->validateBlueprint([
            'sites' => [['title' => 'X', 'theme' => 'default'], ['title' => 'Y']],
        ]);
        $this->assertSame([], $errors);
    }

    public function testValidatesAStandaloneSitesPartial(): void
    {
        $this->assertSame([], $this->validator()->validatePartial([
            ['title' => 'A', 'slug' => 'a', 'isPublic' => false],
            ['title' => 'B'],
        ], 'sites'));

        $errors = $this->validator()->validatePartial([
            ['title' => 'A'],
            ['slug' => 'no-title', 'colour' => 'red'],
        ], 'sites');
        $this->assertNotEmpty($errors);
        foreach ($errors as $error) {
            $this->assertStringStartsWith('/1', $error);
        }
    }

    public function testASitesPartialMustBeAList(): void
    {
        // the schema's siteList (spec v0.2.0) says so, as for the other lists
        $this->assertSame(['/: The data (object) must match the type: array'], $this->validator()->validatePartial(['title' => 'A'], 'sites'));
    }

    public function testAcceptsTheCoreSourceInTheCliExtension(): void
    {
        $this->assertSame([], $this->validator()->validateBlueprint([
            'install' => ['title' => 'Demo'],
            'x-omeka-s-cli' => ['install' => ['source' => './core/omeka-s-4.1.1.zip']],
        ]));
    }

    public function testTheBundledSchemaPathIsTheFallbackFile(): void
    {
        $this->assertSame(BlueprintValidator::bundledSchemaPath(), (new BlueprintValidator())->schemaFile());
    }

    public function testValidatesADocumentAsWritten(): void
    {
        $validator = $this->validator();
        $this->assertSame([], $validator->validateDocument(['modules' => [['name' => 'M', 'source' => './zips/M.zip']]], null));
        $this->assertSame([], $validator->validateDocument([['name' => 'M', 'source' => './zips/M.zip']], 'modules'));
        $this->assertNotSame([], $validator->validateDocument(['modulez' => []], null));
        $this->assertNotSame([], $validator->validateDocument([['nme' => 'M']], 'modules'));
    }

    public function testValidateResolvedOnlyRunsTheChecksTheSchemaCannotExpress(): void
    {
        $validator = $this->validator();
        // not a schema check: an unknown key passes here (the loader validated each document already)
        $this->assertSame([], $validator->validateResolved(['modulez' => []]));
        $errors = $validator->validateResolved([
            'sites' => [['title' => 'S', 'slug' => 's', 'permissions' => [['user' => 'nobody@example.org', 'role' => 'viewer']]]],
        ]);
        $this->assertNotSame([], $errors);
    }

    public function testSitesTakeAnImport(): void
    {
        // spec v0.2.0 (#25): `sites` is a siteList, an `$import` entry like the other lists; a sites partial
        // is validated against it
        $validator = $this->validator();
        $this->assertSame([], $validator->validateDocument(['sites' => [['$import' => './sites.json'], ['title' => 'S']]], null));
        $this->assertSame([], $validator->validateDocument([['$import' => './more-sites.json'], ['title' => 'S']], 'sites'));
        $this->assertNotSame([], $validator->validateDocument(['sites' => [['$import' => './s.json', 'title' => 'S']]], null));
    }
}
