<?php
namespace Tests\Cli\Extension;

use Composer\InstalledVersions;
use OSC\Cli\Extension\DiscoveredExtensions;
use OSC\Cli\Extension\DiscoveredExtensionsBuilder;
use OSC\Cli\Extension\ExtensionCommandAdapter;
use OSC\Cli\Extension\ExtensionDiscovery;
use OSC\Cli\Extension\ExtensionLoader;
use OSC\Cli\Extension\ExtensionsUnavailable;
use OSC\Cli\GlobalOptions;
use OSC\Exceptions\OmekaNotInstalledException;
use OSC\Omeka\ModuleApi;
use OSC\Omeka\OmekaContext;
use OSC\Omeka\OmekaInstance;
use OSC\Omeka\OmekaInstanceFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Cli\Extension\Fixtures\DemoListCommand;
use Tests\Omeka\FakeOmekaDir;
use Tests\Support\FakeOmekaInstance;
use Tests\Support\FakeOmekaInstanceFactory;

#[CoversClass(ExtensionLoader::class)]
#[CoversClass(ExtensionsUnavailable::class)]
#[UsesClass(ExtensionDiscovery::class)]
#[UsesClass(DiscoveredExtensionsBuilder::class)]
#[UsesClass(DiscoveredExtensions::class)]
#[UsesClass(ExtensionCommandAdapter::class)]
#[UsesClass(OmekaContext::class)]
#[UsesClass(OmekaInstance::class)]
#[UsesClass(OmekaInstanceFactory::class)]
#[UsesClass(ModuleApi::class)]
#[UsesClass(GlobalOptions::class)]
#[UsesClass(OmekaNotInstalledException::class)]
class ExtensionLoaderTest extends TestCase
{
    use FakeOmekaDir;
    use FakeOmekaInstance;

    private const BUILT_IN_NAMES = ['module:list'];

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
        $context = new OmekaContext(null, $root, new FakeOmekaInstanceFactory(function (string $path) use ($start) {
            $this->starts++;
            return $start($path);
        }));
        return new ExtensionLoader($context, new ExtensionDiscovery('0.1.0'));
    }

    public function testTheActiveModulesCommandsAreFound(): void
    {
        $found = $this->loader(['Demo' => ['omeka_s_cli' => ['commands' => [DemoListCommand::class]]], 'Plain' => []])
            ->load(self::BUILT_IN_NAMES, new GlobalOptions());
        $this->assertSame(['demo:list'], array_map(fn ($command) => $command->name(), $found->commands()));
    }

    public function testNoOmekaSIsExplained(): void
    {
        $loader = new ExtensionLoader(new OmekaContext(null, $this->emptyTempDir(), new FakeOmekaInstanceFactory(function () {
            $this->starts++;
        })), new ExtensionDiscovery('0.1.0'));
        $found = $loader->load(self::BUILT_IN_NAMES, new GlobalOptions());
        $this->assertSame([], $found->commands());
        $this->assertSame(0, $this->starts);
        $this->assertSame(
            ['Extension commands could not be loaded: no Omeka S installation found (run omeka-s-cli inside one, or pass --base-path)'],
            $found->notFoundReasons('demo:list')
        );
    }

    public function testAnOmekaSThatIsNotInstalledIsExplained(): void
    {
        $loader = $this->loader(start: fn (string $path) => $this->fakeOmekaInstance($path, isInstalled: false));
        $found = $loader->load(self::BUILT_IN_NAMES, new GlobalOptions());
        $this->assertSame([], $found->commands());
        $this->assertInstanceOf(OmekaNotInstalledException::class, $found->failure());
        $this->assertSame(['Extension commands could not be loaded: Omeka S is not installed.'], $found->notFoundReasons('demo:list'));
    }

    public function testAFailingStartIsExplained(): void
    {
        $loader = $this->loader(start: fn () => throw new \Exception('Failed to initialize Omeka S instance: no database'));
        $found = $loader->load(self::BUILT_IN_NAMES, new GlobalOptions());
        $this->assertSame([], $found->commands());
        $this->assertSame(
            ['Extension commands could not be loaded: Failed to initialize Omeka S instance: no database'],
            $found->notFoundReasons('demo:list')
        );
    }

    public function testALeftOutNameSaysWhy(): void
    {
        $loader = $this->loader(['Demo' => ['omeka_s_cli' => ['api' => '^9', 'commands' => [DemoListCommand::class]]]]);
        $found = $loader->load(self::BUILT_IN_NAMES, new GlobalOptions());
        $this->assertSame([], $found->commands());
        $this->assertSame(
            ['demo:list is provided by module Demo, but is left out: it needs extension API ^9; this omeka-s-cli provides 0.1.0'],
            $found->notFoundReasons('demo:list')
        );
    }

    public function testModuleReasonsExplainAnUnknownName(): void
    {
        $loader = $this->loader(['Demo' => ['omeka_s_cli' => ['commands' => 'Demo\Cli']]]);
        $this->assertSame(
            ['Module Demo: its extension commands are left out: omeka_s_cli.commands is not a list of class names'],
            $loader->load(self::BUILT_IN_NAMES, new GlobalOptions())->notFoundReasons('demo:list')
        );
    }

    public function testNothingToSayForAnUnknownName(): void
    {
        $loader = $this->loader(['Demo' => ['omeka_s_cli' => ['commands' => [DemoListCommand::class]]]]);
        $this->assertSame([], $loader->load(self::BUILT_IN_NAMES, new GlobalOptions())->notFoundReasons('modul:list'));
    }

    /** Every type the contracts package ships is loaded from omeka-s-cli before Omeka S starts. */
    public function testEveryContractTypeIsPreloaded(): void
    {
        $src = InstalledVersions::getInstallPath(ExtensionDiscovery::API_PACKAGE) . '/src';
        $shipped = array_map(fn (string $file) => 'OSC\\Extension\\' . basename($file, '.php'), glob("{$src}/*.php"));
        $preloaded = ExtensionLoader::CONTRACT_TYPES;
        sort($shipped);
        sort($preloaded);
        $this->assertNotEmpty($shipped);
        $this->assertSame($shipped, $preloaded);
    }
}
