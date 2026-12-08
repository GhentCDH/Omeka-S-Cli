<?php
namespace Tests\Cli\Extension;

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

require_once __DIR__ . '/ExtensionFixtures.php';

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
            'Module Demo: ' . UnprefixedCommand::class . " is left out: its name 'list' is not prefix:name",
            'Module Demo: ' . ReservedPrefixCommand::class . " is left out: its prefix 'module:' belongs to omeka-s-cli's own commands",
        ], $found->warnings());
        $this->assertSame(
            "module:hijack is provided by module Demo, but is left out: its prefix 'module:' belongs to omeka-s-cli's own commands",
            $found->reasonFor('module:hijack')
        );
        $this->assertNull($found->reasonFor('demo:list'));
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
}
