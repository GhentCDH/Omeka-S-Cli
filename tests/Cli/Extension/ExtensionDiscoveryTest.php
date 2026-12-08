<?php
namespace Tests\Cli\Extension;

use Composer\InstalledVersions;
use OSC\Cli\Extension\DiscoveredExtensions;
use OSC\Cli\Extension\ExtensionCommandAdapter;
use OSC\Cli\Extension\ExtensionDiscovery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Cli\Extension\Fixtures\DemoListCommand;
use Tests\Cli\Extension\Fixtures\DemoShowCommand;
use Tests\Cli\Extension\Fixtures\GlobalFlagCommand;
use Tests\Cli\Extension\Fixtures\NamelessCommand;
use Tests\Cli\Extension\Fixtures\NotACommand;
use Tests\Cli\Extension\Fixtures\ReservedPrefixCommand;
use Tests\Cli\Extension\Fixtures\ThrowingConfigureCommand;
use Tests\Cli\Extension\Fixtures\ThrowingConstructorCommand;
use Tests\Cli\Extension\Fixtures\UnprefixedCommand;


#[CoversClass(ExtensionDiscovery::class)]
#[CoversClass(DiscoveredExtensions::class)]
#[UsesClass(ExtensionCommandAdapter::class)]
class ExtensionDiscoveryTest extends TestCase
{
    private const BUILT_IN_NAMES = ['module:list', 'core:status', 'self-update'];
    private const GLOBAL_FLAGS = ['-b', '--base-path', '--offline', '-q', '--quiet'];

    private function discover(array $modules, ?string $apiVersion = '0.1.0'): DiscoveredExtensions
    {
        return (new ExtensionDiscovery($apiVersion))->discover($modules, self::BUILT_IN_NAMES, self::GLOBAL_FLAGS);
    }

    /** @return string[] */
    private static function names(DiscoveredExtensions $found): array
    {
        return array_map(fn (ExtensionCommandAdapter $command) => $command->name(), $found->commands());
    }

    public function testAModuleWithoutConfigAddsNothing(): void
    {
        $found = $this->discover(['Plain' => null, 'Other' => ['api' => '^0.1']]);
        $this->assertSame([], $found->commands());
        $this->assertSame([], $found->warnings());
    }

    public function testDeclaredCommandsAreAdapted(): void
    {
        $found = $this->discover(['Demo' => ['commands' => [DemoListCommand::class, DemoShowCommand::class]]]);
        $this->assertSame(['demo:list', 'demo:show'], self::names($found));
        $this->assertSame([], $found->warnings());
    }

    public static function badClasses(): array
    {
        return [
            'missing' => ['Missing\Klass', 'Module Demo: Missing\Klass is left out: the class does not exist'],
            'no interface' => [NotACommand::class, 'Module Demo: ' . NotACommand::class . ' is left out: it does not implement OSC\Extension\Command'],
            'constructor throws' => [ThrowingConstructorCommand::class, 'Module Demo: ' . ThrowingConstructorCommand::class . ' is left out: it could not be created: boom'],
            'configure throws' => [ThrowingConfigureCommand::class, 'Module Demo: ' . ThrowingConfigureCommand::class . ' is left out: bad config'],
            'no name' => [NamelessCommand::class, 'Module Demo: ' . NamelessCommand::class . ' is left out: declares no command name.'],
        ];
    }

    #[DataProvider('badClasses')]
    public function testABadClassIsLeftOutWithAWarning(string $class, string $warning): void
    {
        $found = $this->discover(['Demo' => ['commands' => [$class, DemoListCommand::class]]]);
        $this->assertSame(['demo:list'], self::names($found));
        $this->assertSame([$warning], $found->warnings());
    }

    public function testTheNameRules(): void
    {
        $found = $this->discover(['Demo' => ['commands' => [UnprefixedCommand::class, ReservedPrefixCommand::class]]]);
        $this->assertSame([], $found->commands());
        $this->assertSame([
            'Module Demo: ' . UnprefixedCommand::class . ' is left out: ' . self::notPrefixName('list'),
            'Module Demo: ' . ReservedPrefixCommand::class . " is left out: its prefix 'module:' belongs to omeka-s-cli's own commands",
        ], $found->warnings());
        $this->assertSame(
            "module:hijack is provided by module Demo, but is left out: its prefix 'module:' belongs to omeka-s-cli's own commands",
            $found->reasonFor('module:hijack')
        );
        $this->assertNull($found->reasonFor('demo:list'));
    }

    private static function notPrefixName(string $name): string
    {
        return "its name '{$name}' is not prefix:name in lowercase letters, digits and single hyphens (e.g. code-snippet:list)";
    }

    public static function extensionNames(): array
    {
        return [
            'prefix:name' => ['demo:list', null],
            'hyphens and digits' => ['code-snippet2:list-all', null],
            'no prefix' => ['list', self::notPrefixName('list')],
            'a double colon' => ['demo::list', self::notPrefixName('demo::list')],
            'two colons' => ['demo:list:all', self::notPrefixName('demo:list:all')],
            'a leading dash' => ['-demo:list', self::notPrefixName('-demo:list')],
            'a trailing dash' => ['demo:list-', self::notPrefixName('demo:list-')],
            'a double dash' => ['demo:list--all', self::notPrefixName('demo:list--all')],
            'an empty prefix' => [':list', self::notPrefixName(':list')],
            'an empty name' => ['demo:', self::notPrefixName('demo:')],
            'a space' => ['demo:list all', self::notPrefixName('demo:list all')],
            'uppercase' => ['Demo:list', self::notPrefixName('Demo:list')],
            'an underscore' => ['demo_x:list', self::notPrefixName('demo_x:list')],
            'a leading digit' => ['2demo:list', self::notPrefixName('2demo:list')],
            'a built-in prefix' => ['module:hijack', "its prefix 'module:' belongs to omeka-s-cli's own commands"],
            'taken by another module' => ['demo:show', 'demo:show is already provided by module A'],
        ];
    }

    #[DataProvider('extensionNames')]
    public function testAssertExtensionName(string $name, ?string $reason): void
    {
        if ($reason !== null) {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage($reason);
        }
        ExtensionDiscovery::assertExtensionName($name, self::BUILT_IN_NAMES, ['demo:show' => 'A']);
        $this->addToAssertionCount(1);
    }

    public function testAGlobalFlagIsLeftOut(): void
    {
        $found = $this->discover(['Demo' => ['commands' => [GlobalFlagCommand::class]]]);
        $this->assertSame([], $found->commands());
        $this->assertSame(
            ['Module Demo: Tests\Cli\Extension\Fixtures\GlobalFlagCommand is left out: it declares --offline, a global option'],
            $found->warnings()
        );
        $this->assertSame(
            'demo:flag is provided by module Demo, but is left out: it declares --offline, a global option',
            $found->reasonFor('demo:flag')
        );
    }

    public function testTheFirstModuleKeepsAName(): void
    {
        $found = $this->discover([
            'A' => ['commands' => [DemoListCommand::class]],
            'B' => ['commands' => [DemoListCommand::class]],
        ]);
        $this->assertSame(['demo:list'], self::names($found));
        $this->assertSame(
            ['Module B: ' . DemoListCommand::class . ' is left out: demo:list is already provided by module A'],
            $found->warnings()
        );
    }

    public function testCommandsIsNotAList(): void
    {
        $found = $this->discover(['Demo' => ['commands' => 'Demo\Cli']]);
        $this->assertSame([], $found->commands());
        $this->assertSame(
            ['Module Demo: its extension commands are left out: omeka_s_cli.commands is not a list of class names'],
            $found->warnings()
        );
        $this->assertSame($found->warnings(), $found->moduleReasons());
    }

    public static function apiConstraints(): array
    {
        $prefix = 'Module Demo: its extension commands are left out: ';
        return [
            'satisfied' => ['^0.1', '0.1.0', null],
            'too new' => ['^1.2', '0.1.0', 'it needs extension API ^1.2; this omeka-s-cli provides 0.1.0'],
            'invalid' => ['not a constraint', '0.1.0', "its api constraint 'not a constraint' is not a valid version constraint"],
            'not a string' => [[1], '0.1.0', "its api constraint '[1]' is not a valid version constraint"],
            'unknown version' => ['^0.1', null, 'it needs extension API ^0.1; this omeka-s-cli provides an unknown version'],
        ];
    }

    #[DataProvider('apiConstraints')]
    public function testTheApiConstraint(mixed $api, ?string $apiVersion, ?string $reason): void
    {
        $found = $this->discover(['Demo' => ['api' => $api, 'commands' => [DemoListCommand::class]]], $apiVersion);
        if ($reason === null) {
            $this->assertSame(['demo:list'], self::names($found));
            $this->assertSame([], $found->warnings());
            return;
        }
        $this->assertSame([], $found->commands());
        $this->assertSame(["Module Demo: its extension commands are left out: {$reason}"], $found->warnings());
        $this->assertSame("demo:list is provided by module Demo, but is left out: {$reason}", $found->reasonFor('demo:list'));
        $this->assertSame([], $found->moduleReasons());
    }

    public function testTwoModulesWithDifferentApiConstraints(): void
    {
        $found = $this->discover([
            'A' => ['api' => '^0.1', 'commands' => [DemoListCommand::class]],
            'B' => ['api' => '^2.0', 'commands' => [DemoShowCommand::class]],
        ]);
        $this->assertSame(['demo:list'], self::names($found));
        $this->assertNull($found->reasonFor('demo:list'));
        $this->assertSame(
            'demo:show is provided by module B, but is left out: it needs extension API ^2.0; this omeka-s-cli provides 0.1.0',
            $found->reasonFor('demo:show')
        );
    }

    public function testAnApiSkippedModuleWhoseNamesCannotBeLearned(): void
    {
        $found = $this->discover(['Demo' => ['api' => '^2.0', 'commands' => [ThrowingConfigureCommand::class]]]);
        $warning = 'Module Demo: its extension commands are left out: it needs extension API ^2.0; this omeka-s-cli provides 0.1.0';
        $this->assertSame([$warning], $found->warnings());
        $this->assertSame([$warning], $found->moduleReasons());
    }

    public function testWithInstalledApiVersionChecksAgainstTheInstalledPackage(): void
    {
        $installed = ltrim((string) InstalledVersions::getPrettyVersion('omeka-s-contrib/omeka-s-cli-extension'), 'v');
        $found = ExtensionDiscovery::withInstalledApiVersion()
            ->discover(['Demo' => ['api' => '^99', 'commands' => [DemoListCommand::class]]], self::BUILT_IN_NAMES, self::GLOBAL_FLAGS);
        $this->assertSame(
            ["Module Demo: its extension commands are left out: it needs extension API ^99; this omeka-s-cli provides {$installed}"],
            $found->warnings()
        );
    }
}
