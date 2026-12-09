<?php
namespace Tests\Database;

use OSC\Addon\AddonIni;
use OSC\Addon\AddonType;
use OSC\Addon\AddonVersion;
use OSC\Addon\InstalledAddons;
use OSC\Database\OmekaRecords;
use OSC\Database\RestoredInstanceCheck;
use OSC\Helper\Path;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RestoredInstanceCheck::class)]
#[UsesClass(OmekaRecords::class)]
#[UsesClass(InstalledAddons::class)]
#[UsesClass(AddonIni::class)]
#[UsesClass(AddonType::class)]
#[UsesClass(AddonVersion::class)]
#[UsesClass(Path::class)]
class RestoredInstanceCheckTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/restored_check_' . uniqid();
        mkdir("{$this->dir}/modules/Mapping/config", 0700, true);
        mkdir("{$this->dir}/themes/default/config", 0700, true);
        file_put_contents("{$this->dir}/modules/Mapping/config/module.ini", "[info]\nname = \"Mapping\"\nversion = \"2.1.0\"\n");
        file_put_contents("{$this->dir}/themes/default/config/theme.ini", "[info]\nname = \"Default\"\nversion = \"1.9.2\"\n");
    }

    protected function tearDown(): void
    {
        Path::removeFolder($this->dir);
    }

    private function findings(OmekaRecords $records, ?string $codeVersion = '4.2.1'): array
    {
        return (new RestoredInstanceCheck(new InstalledAddons($this->dir), $codeVersion))->findings($records);
    }

    public function testNothingToSayWhenEverythingMatches(): void
    {
        $this->assertSame([], $this->findings(new OmekaRecords('4.2.1', ['Mapping' => '2.1.0'], ['default'])));
    }

    public function testAnotherOmekaVersionSuggestsMigrate(): void
    {
        $this->assertSame(
            ['The database is from Omeka S 4.1.1, the code is 4.2.1: run core:migrate.'],
            $this->findings(new OmekaRecords('4.1.1', [], []))
        );
    }

    public function testAnUnknownCodeVersionSaysNothing(): void
    {
        $this->assertSame([], $this->findings(new OmekaRecords('4.1.1', [], []), null));
        $this->assertSame([], $this->findings(new OmekaRecords(null, [], [])));
    }

    public function testAMissingModule(): void
    {
        $this->assertSame(
            ['Module NoSuchModule 1.0.0 is in the database but not in modules/.'],
            $this->findings(new OmekaRecords('4.2.1', ['Mapping' => '2.1.0', 'NoSuchModule' => '1.0.0'], []))
        );
    }

    public function testAnotherModuleVersion(): void
    {
        $this->assertSame(
            ['Module Mapping is 2.0.0 in the database and 2.1.0 in modules/: run module:upgrade Mapping if the code is newer.'],
            $this->findings(new OmekaRecords('4.2.1', ['Mapping' => '2.0.0'], []))
        );
    }

    public function testAMissingTheme(): void
    {
        $this->assertSame(
            ['Theme freedom is used by a site but not in themes/.'],
            $this->findings(new OmekaRecords('4.2.1', [], ['default', 'freedom']))
        );
    }

    public function testFindingsComeInOrder(): void
    {
        $findings = $this->findings(new OmekaRecords('4.1.1', ['Zeta' => '1', 'Alpha' => '1'], ['freedom']), '4.2.1');
        $this->assertCount(4, $findings);
        $this->assertStringStartsWith('The database is from', $findings[0]);
        $this->assertStringStartsWith('Module Alpha', $findings[1]);
        $this->assertStringStartsWith('Module Zeta', $findings[2]);
        $this->assertStringStartsWith('Theme freedom', $findings[3]);
    }
}
