<?php
namespace Tests\Cli;

use Ahc\Cli\Output\Writer;
use OSC\Cli\Application;
use OSC\Cli\Colors;
use OSC\Cli\Extension\DiscoveredExtensions;
use OSC\Cli\Extension\DiscoveredExtensionsBuilder;
use OSC\Cli\Extension\ExtensionCommandAdapter;
use OSC\Cli\Extension\ExtensionDiscovery;
use OSC\Cli\Extension\ExtensionLoader;
use OSC\Cli\Extension\ExtensionsUnavailable;
use OSC\Cli\Interactor;
use OSC\Commands\AbstractCommand;
use OSC\Helper\Offline;
use OSC\Omeka\ModuleApi;
use OSC\Omeka\OmekaContext;
use OSC\Omeka\OmekaInstance;
use OSC\Omeka\OmekaInstanceFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Cli\Extension\Fixtures\DemoListCommand;
use Tests\Omeka\FakeOmekaDir;
use Tests\Support\FakeOmekaInstance;
use Tests\Support\FakeOmekaInstanceFactory;


/** An Application on a given Omeka S context (a fake Omeka S); its messages go to a file. */
class ExtensionsTestApplication extends Application
{
    /** @var array<int, ?string> The --base-path value of each context the application made */
    public array $basePaths = [];

    private ?Writer $messages = null;

    /** @param \Closure(): OmekaContext $newContext */
    public function __construct(private readonly \Closure $newContext, private readonly string $messagesFile)
    {
        parent::__construct('test', '1.0', fn (int $exitCode = 0) => $exitCode);
    }

    protected function newOmekaContext(): OmekaContext
    {
        $this->basePaths[] = $this->globalOptions()->value('basePath');
        return ($this->newContext)();
    }

    protected function messageWriter(): Writer
    {
        // one writer: a Writer truncates its file when it opens it
        return $this->messages ??= new Writer($this->messagesFile);
    }
}

#[CoversClass(Application::class)]
#[UsesClass(ExtensionLoader::class)]
#[UsesClass(ExtensionsUnavailable::class)]
#[UsesClass(ExtensionDiscovery::class)]
#[UsesClass(DiscoveredExtensionsBuilder::class)]
#[UsesClass(DiscoveredExtensions::class)]
#[UsesClass(ExtensionCommandAdapter::class)]
#[UsesClass(OmekaContext::class)]
#[UsesClass(OmekaInstance::class)]
#[UsesClass(OmekaInstanceFactory::class)]
#[UsesClass(ModuleApi::class)]
class ApplicationExtensionsTest extends TestCase
{
    use FakeOmekaDir;
    use FakeOmekaInstance;

    /** A module whose second command class does not exist: one warning. */
    private const WITH_A_MISSING_CLASS = ['Demo' => ['commands' => [DemoListCommand::class, 'Missing\Klass']]];

    private string $dataFile;
    private string $messagesFile;
    private string|false $skipEnv;
    private bool $builtInRan = false;

    protected function setUp(): void
    {
        $this->dataFile = tempnam(sys_get_temp_dir(), 'osc-app-ext-data-');
        $this->messagesFile = tempnam(sys_get_temp_dir(), 'osc-app-ext-msg-');
        $this->skipEnv = getenv(ExtensionLoader::SKIP_ENV);
        putenv(ExtensionLoader::SKIP_ENV);
    }

    protected function tearDown(): void
    {
        @unlink($this->dataFile);
        @unlink($this->messagesFile);
        $this->removeFakeOmekaDirs();
        Colors::reset();
        Offline::setEnabled(false);
        putenv($this->skipEnv === false ? ExtensionLoader::SKIP_ENV : ExtensionLoader::SKIP_ENV . "={$this->skipEnv}");
    }

    /**
     * An application with the built-in module:list, on a fake Omeka S whose active modules declare $configs.
     *
     * @param array<string, ?array> $configs Module name => its omeka_s_cli config
     */
    private function app(
        array $configs = ['Demo' => ['commands' => [DemoListCommand::class]]],
        bool $isInstalled = true,
    ): ExtensionsTestApplication {
        $moduleConfigs = array_map(fn (?array $config) => ['omeka_s_cli' => $config], $configs);
        $newContext = fn (): OmekaContext => new OmekaContext(null, $this->fakeOmekaDir(), new FakeOmekaInstanceFactory(
            fn (string $path) => $this->fakeOmekaInstance($path, $moduleConfigs, $isInstalled),
        ));
        $app = new ExtensionsTestApplication($newContext, $this->messagesFile);
        $app->io(new Interactor(null, $this->dataFile));
        $test = $this;
        $app->add(new class ('module:list', $test) extends AbstractCommand {
            public function __construct(string $name, private readonly ApplicationExtensionsTest $test)
            {
                parent::__construct($name);
            }

            public function execute(): int
            {
                $this->test->builtInRan();
                return 0;
            }
        });
        return $app;
    }

    public function builtInRan(): void
    {
        $this->builtInRan = true;
    }

    private function data(): string
    {
        return (string) file_get_contents($this->dataFile);
    }

    private function messages(): string
    {
        return (string) file_get_contents($this->messagesFile);
    }

    public function testTheLoaderUsesTheRunsContext(): void
    {
        // the loader's own context would start a real Omeka S in the fake directory: demo:list not found
        $app = $this->app();
        $this->assertSame(3, $app->handle(['omeka-s-cli', 'demo:list']));
        $app->omekaContext();
        $this->assertCount(1, $app->basePaths);
    }

    public function testABuiltInNeverDiscovers(): void
    {
        $app = $this->app();
        $this->assertSame(0, $app->handle(['omeka-s-cli', 'module:list']));
        $this->assertTrue($this->builtInRan);
        $this->assertSame([], $app->basePaths);
    }

    public static function namesThatCannotBeExtensions(): array
    {
        return [
            'no prefix' => ['list'],
            'a built-in prefix' => ['module:lst'],
        ];
    }

    #[DataProvider('namesThatCannotBeExtensions')]
    public function testANameNoExtensionCanHaveNeverLoads(string $name): void
    {
        $app = $this->app();
        $this->assertSame(127, $app->handle(['omeka-s-cli', $name]));
        $this->assertSame([], $app->basePaths);
        $this->assertSame('', $this->messages());
    }

    public function testAnUnknownNameDiscoversAndRuns(): void
    {
        $this->assertSame(3, $this->app()->handle(['omeka-s-cli', 'demo:list']));
        $this->assertSame('demo', $this->data());
    }

    public static function basePathLines(): array
    {
        return [
            'after, short' => [['demo:list', '-b', '/srv/o'], '/srv/o'],
            'after, long with =' => [['demo:list', '--base-path=/srv/o'], '/srv/o'],
            'before the name' => [['-b', '/srv/o', 'demo:list'], '/srv/o'],
            'none' => [['demo:list'], null],
        ];
    }

    #[DataProvider('basePathLines')]
    public function testTheBasePathComesFromTheRegistry(array $line, ?string $basePath): void
    {
        $app = $this->app();
        $this->assertSame(3, $app->handle(['omeka-s-cli', ...$line]));
        $this->assertSame([$basePath], $app->basePaths);
        $this->assertSame('demo', $this->data());
    }

    public function testTheOptOutNeverDiscovers(): void
    {
        $app = $this->app();
        $this->assertSame(127, $app->handle(['omeka-s-cli', 'demo:list', '--skip-extensions']));
        $this->assertSame([], $app->basePaths);
        $this->assertStringContainsString('Extension commands are off (--skip-extensions or OMEKA_S_CLI_SKIP_EXTENSIONS).', $this->messages());

        putenv(ExtensionLoader::SKIP_ENV . '=1');
        $app = $this->app();
        $this->assertSame(127, $app->handle(['omeka-s-cli', 'demo:list']));
        $this->assertSame([], $app->basePaths);
    }

    /** With extension commands off, a name that can't be one gets no note about them. */
    public function testTheOptOutSaysNothingForATypo(): void
    {
        $this->assertSame(127, $this->app()->handle(['omeka-s-cli', 'lst', '--skip-extensions']));
        $this->assertStringContainsString('Command lst not found', $this->data());
        $this->assertStringNotContainsString('Extension commands', $this->messages());
    }

    public function testATypoOfABuiltInStaysAPlainTypo(): void
    {
        $this->assertSame(127, $this->app([])->handle(['omeka-s-cli', 'modul:list']));
        $this->assertStringContainsString('Command modul:list not found', $this->data());
        $this->assertStringContainsString('Did you mean module:list?', $this->data());
        $this->assertStringNotContainsString('Extension commands', $this->messages());
    }

    public function testASkippedNameSaysWhy(): void
    {
        $app = $this->app(['Demo' => ['api' => '^9', 'commands' => [DemoListCommand::class]]]);
        $this->assertSame(127, $app->handle(['omeka-s-cli', 'demo:list']));
        $this->assertStringContainsString(
            'demo:list is provided by module Demo, but is left out: it needs extension API ^9; this omeka-s-cli provides ',
            $this->messages()
        );
    }

    public function testALoadFailureIsExplained(): void
    {
        $app = $this->app(isInstalled: false);
        $this->assertSame(127, $app->handle(['omeka-s-cli', 'demo:list']));
        $this->assertStringContainsString('Extension commands could not be loaded: Omeka S is not installed', $this->messages());
        $this->assertStringNotContainsString('#0 ', $this->messages());
    }

    public function testALoadFailureShowsItsTraceWithDebug(): void
    {
        $this->assertSame(127, $this->app(isInstalled: false)->handle(['omeka-s-cli', 'demo:list', '--debug']));
        $this->assertStringContainsString('Extension commands could not be loaded: Omeka S is not installed', $this->messages());
        $this->assertStringContainsString('#0 ', $this->messages());
    }

    public static function quietLines(): array
    {
        return [
            'after' => [['demo:list', '-q']],
            'before' => [['-q', 'demo:list']],
        ];
    }

    public function testWarningsAreShown(): void
    {
        $app = $this->app(self::WITH_A_MISSING_CLASS);
        $this->assertSame(3, $app->handle(['omeka-s-cli', 'demo:list']));
        $this->assertStringContainsString('Module Demo: Missing\Klass is left out: the class does not exist', $this->messages());
    }

    #[DataProvider('quietLines')]
    public function testWarningsAreSilencedByQuiet(array $line): void
    {
        $app = $this->app(self::WITH_A_MISSING_CLASS);
        $this->assertSame(3, $app->handle(['omeka-s-cli', ...$line]));
        $this->assertStringNotContainsString('Module Demo', $this->messages());
    }

    public function testWarningsStayOffTheData(): void
    {
        $app = $this->app(self::WITH_A_MISSING_CLASS);
        $this->assertSame(3, $app->handle(['omeka-s-cli', 'demo:list', '--json']));
        $this->assertStringNotContainsString('Module Demo', $this->data());
        $this->assertStringContainsString('Module Demo: Missing\Klass is left out', $this->messages());
    }

    public static function listLines(): array
    {
        return [
            'no arguments' => [[]],
            '--help' => [['--help']],
        ];
    }

    #[DataProvider('listLines')]
    public function testTheListShowsExtensionCommands(array $line): void
    {
        $this->app()->handle(['omeka-s-cli', ...$line]);
        $this->assertStringContainsString('module:list', $this->data());
        $this->assertStringContainsString('demo:list', $this->data());
    }

    public function testTheListFallsBackSilently(): void
    {
        $this->app(isInstalled: false)->handle(['omeka-s-cli']);
        $this->assertStringContainsString('module:list', $this->data());
        $this->assertSame('', $this->messages());
    }

    public function testTheListHonoursTheOptOut(): void
    {
        $app = $this->app();
        $app->handle(['omeka-s-cli', '--skip-extensions']);
        $this->assertSame([], $app->basePaths);
        $this->assertStringNotContainsString('demo:list', $this->data());
    }

    public function testABuiltInsHelpNeverDiscovers(): void
    {
        $app = $this->app();
        $app->handle(['omeka-s-cli', 'module:list', '--help']);
        $this->assertSame([], $app->basePaths);
    }

    public function testTheListPrintsWarnings(): void
    {
        $this->app(self::WITH_A_MISSING_CLASS)->handle(['omeka-s-cli']);
        $this->assertStringContainsString('Module Demo: Missing\Klass is left out: the class does not exist', $this->messages());
    }

    public function testTheListPrintsNoWarningsWhenQuiet(): void
    {
        $this->app(self::WITH_A_MISSING_CLASS)->handle(['omeka-s-cli', '-q']);
        $this->assertSame('', $this->messages());
    }

    public function testTheListUsesTheBasePath(): void
    {
        $app = $this->app();
        $app->handle(['omeka-s-cli', '-b', '/srv/o']);
        $this->assertSame(['/srv/o'], $app->basePaths);
        $this->assertStringContainsString('demo:list', $this->data());
    }
}
