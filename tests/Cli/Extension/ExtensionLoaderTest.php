<?php
namespace Tests\Cli\Extension;

use OSC\Cli\Extension\DiscoveredExtensions;
use OSC\Cli\Extension\ExtensionCommandAdapter;
use OSC\Cli\Extension\ExtensionDiscovery;
use OSC\Cli\Extension\ExtensionLoader;
use OSC\Cli\Extension\ExtensionsUnavailable;
use OSC\Omeka\ModuleApi;
use OSC\Omeka\OmekaContext;
use OSC\Omeka\OmekaInstance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Cli\Extension\Fixtures\DemoListCommand;
use Tests\Omeka\FakeOmekaDir;
use Tests\Support\FakeOmekaInstance;

#[CoversClass(ExtensionLoader::class)]
#[CoversClass(ExtensionsUnavailable::class)]
#[UsesClass(ExtensionDiscovery::class)]
#[UsesClass(DiscoveredExtensions::class)]
#[UsesClass(ExtensionCommandAdapter::class)]
#[UsesClass(OmekaContext::class)]
#[UsesClass(OmekaInstance::class)]
#[UsesClass(ModuleApi::class)]
class ExtensionLoaderTest extends TestCase
{
    use FakeOmekaDir;
    use FakeOmekaInstance;

    private const BUILT_IN_NAMES = ['module:list'];
    private const GLOBAL_FLAGS = ['-b', '--base-path'];

    /** How often the fake Omeka S was started. */
    private int $starts = 0;

    protected function tearDown(): void
    {
        $this->removeFakeOmekaDirs();
    }

    /** A loader on a fake Omeka S directory, whose start runs $start (default: an installed instance with $modules). */
    private function loader(array $moduleConfigs = [], ?\Closure $start = null): ExtensionLoader
    {
        $root = $this->fakeOmekaDir();
        $start ??= fn (string $path) => $this->fakeOmekaInstance($path, $moduleConfigs);
        $context = new OmekaContext(null, $root, null, function (string $path) use ($start) {
            $this->starts++;
            return $start($path);
        });
        return new ExtensionLoader($context, new ExtensionDiscovery('0.1.0'));
    }

    public function testTheActiveModulesCommandsAreFound(): void
    {
        $found = $this->loader(['Demo' => ['omeka_s_cli' => ['commands' => [DemoListCommand::class]]], 'Plain' => []])
            ->load(self::BUILT_IN_NAMES, self::GLOBAL_FLAGS);
        $this->assertSame(['demo:list'], array_map(fn ($command) => $command->name(), $found->commands()));
    }

    public function testNoOmekaSIsExplained(): void
    {
        $loader = new ExtensionLoader(new OmekaContext(null, $this->emptyTempDir(), null, function () {
            $this->starts++;
        }), new ExtensionDiscovery('0.1.0'));
        $this->assertNull($loader->load(self::BUILT_IN_NAMES, self::GLOBAL_FLAGS));
        $this->assertSame(0, $this->starts);
        $this->assertSame(
            ['Extension commands could not be loaded: no Omeka S installation found (run omeka-s-cli inside one, or pass --base-path)'],
            $loader->notFoundReasons('demo:list')
        );
    }

    public function testAnOmekaSThatIsNotInstalledIsExplained(): void
    {
        $loader = $this->loader(start: fn (string $path) => $this->fakeOmekaInstance($path, isInstalled: false));
        $this->assertNull($loader->load(self::BUILT_IN_NAMES, self::GLOBAL_FLAGS));
        $this->assertSame(['Extension commands could not be loaded: Omeka S is not installed'], $loader->notFoundReasons('demo:list'));
    }

    public function testAFailingStartIsExplained(): void
    {
        $loader = $this->loader(start: fn () => throw new \Exception('Failed to initialize Omeka S instance: no database'));
        $this->assertNull($loader->load(self::BUILT_IN_NAMES, self::GLOBAL_FLAGS));
        $this->assertSame(
            ['Extension commands could not be loaded: Failed to initialize Omeka S instance: no database'],
            $loader->notFoundReasons('demo:list')
        );
    }

    public function testTheConnectTimeoutIsCappedWhileStarting(): void
    {
        $previous = ini_get('default_socket_timeout');
        $during = null;
        $this->loader(start: function (string $path) use (&$during) {
            $during = ini_get('default_socket_timeout');
            return $this->fakeOmekaInstance($path);
        })->load(self::BUILT_IN_NAMES, self::GLOBAL_FLAGS);
        $this->assertSame('5', $during);
        $this->assertSame($previous, ini_get('default_socket_timeout'));

        $this->loader(start: fn () => throw new \Exception('no database'))->load(self::BUILT_IN_NAMES, self::GLOBAL_FLAGS);
        $this->assertSame($previous, ini_get('default_socket_timeout'));
    }

    public function testALeftOutNameSaysWhy(): void
    {
        $loader = $this->loader(['Demo' => ['omeka_s_cli' => ['api' => '^9', 'commands' => [DemoListCommand::class]]]]);
        $this->assertSame([], $loader->load(self::BUILT_IN_NAMES, self::GLOBAL_FLAGS)->commands());
        $this->assertSame(
            ['demo:list is provided by module Demo, but is left out: it needs extension API ^9; this omeka-s-cli provides 0.1.0'],
            $loader->notFoundReasons('demo:list')
        );
    }

    public function testModuleReasonsExplainAnUnknownName(): void
    {
        $loader = $this->loader(['Demo' => ['omeka_s_cli' => ['commands' => 'Demo\Cli']]]);
        $loader->load(self::BUILT_IN_NAMES, self::GLOBAL_FLAGS);
        $this->assertSame(
            ['Module Demo: its extension commands are left out: omeka_s_cli.commands is not a list of class names'],
            $loader->notFoundReasons('demo:list')
        );
    }

    public function testNothingToSayForAnUnknownName(): void
    {
        $loader = $this->loader(['Demo' => ['omeka_s_cli' => ['commands' => [DemoListCommand::class]]]]);
        $loader->load(self::BUILT_IN_NAMES, self::GLOBAL_FLAGS);
        $this->assertSame([], $loader->notFoundReasons('modul:list'));
    }
}
