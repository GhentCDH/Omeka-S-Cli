<?php
namespace Tests\Spec;

use OSC\Blueprint\BlueprintValidator;
use OSC\Blueprint\OnError;
use OSC\Helper\Config\ItemImportConfig;
use OSC\Helper\Config\MediaConfig;
use OSC\Helper\Config\SiteConfig;
use OSC\Resource\PortableJsonLd;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The spec's own schema fixtures (fixtures/valid, fixtures/invalid, fixtures/valid/partials/<type>),
 * validated with the schema the CLI pins: a valid fixture validates, an invalid one is rejected.
 */
#[CoversClass(BlueprintValidator::class)]
#[UsesClass(OnError::class)]
#[UsesClass(SiteConfig::class)]
#[UsesClass(ItemImportConfig::class)]
#[UsesClass(MediaConfig::class)]
#[UsesClass(PortableJsonLd::class)]
class SchemaFixturesTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function validFixtures(): array
    {
        return self::fixtures('valid/*.json');
    }

    /** @return array<string, array{string}> */
    public static function invalidFixtures(): array
    {
        return self::fixtures('invalid/*.json');
    }

    /** @return array<string, array{string, string}> fixture => [file, partial type] */
    public static function validPartials(): array
    {
        $cases = [];
        foreach (glob(SpecFixtures::dir() . '/fixtures/valid/partials/*/*.json') as $file) {
            $type = basename(dirname($file));
            $cases["{$type}/" . basename($file)] = [$file, $type];
        }
        return $cases;
    }

    #[DataProvider('validFixtures')]
    public function testAValidFixtureValidates(string $file): void
    {
        $this->assertSame([], $this->validator()->validateDocument(self::read($file), null));
    }

    #[DataProvider('invalidFixtures')]
    public function testAnInvalidFixtureIsRejected(string $file): void
    {
        $this->assertNotSame([], $this->validator()->validateDocument(self::read($file), null));
    }

    #[DataProvider('validPartials')]
    public function testAValidPartialValidates(string $file, string $type): void
    {
        $this->assertSame([], $this->validator()->validatePartial(self::read($file), $type));
    }

    public function testTheFixturesAreThere(): void
    {
        // a changed layout of the spec repository must not leave the data providers silently empty
        $this->assertGreaterThanOrEqual(19, count(self::validFixtures()));
        $this->assertGreaterThanOrEqual(30, count(self::invalidFixtures()));
        $this->assertGreaterThanOrEqual(3, count(self::validPartials()));
    }

    public function testTheFixturesAreOfThePinnedRelease(): void
    {
        // bumping the schema pin without the fixtures (or the reverse) would test one release against another
        $this->assertStringContainsString('/schema/' . SpecFixtures::REF . '/', BlueprintValidator::SCHEMA_SOURCE);
    }

    /** The validator on the schema the CLI pins (its local copy), never the tarball's. */
    private function validator(): BlueprintValidator
    {
        return new BlueprintValidator((new BlueprintValidator())->schemaFile());
    }

    /** @return array<string, array{string}> */
    private static function fixtures(string $pattern): array
    {
        $cases = [];
        foreach (glob(SpecFixtures::dir() . '/fixtures/' . $pattern) as $file) {
            $cases[basename($file)] = [$file];
        }
        return $cases;
    }

    private static function read(string $file): mixed
    {
        return json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }
}
