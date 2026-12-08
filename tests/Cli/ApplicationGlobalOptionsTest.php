<?php
namespace Tests\Cli;

use Ahc\Cli\Output\Writer;
use LogicException;
use OSC\Cli\Application;
use OSC\Cli\ColorMode;
use OSC\Cli\Extension\ExtensionLoader;
use OSC\Cli\Colors;
use OSC\Cli\GlobalOption;
use OSC\Cli\HelpWriter;
use OSC\Cli\Interactor;
use OSC\Commands\AbstractCommand;
use OSC\Helper\Offline;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The Application declares the global options, takes them out of argv and gives them their meaning. */
#[CoversClass(Application::class)]
#[CoversClass(Offline::class)]
class ApplicationGlobalOptionsTest extends TestCase
{
    private string $file;
    private string|false $offline;
    private string|false $skipExtensions;
    /** What test:run saw when it ran: null when it did not run. */
    private ?array $ran = null;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'osc-app-global-');
        $this->offline = getenv(Offline::ENV);
        putenv(Offline::ENV);
        $this->skipExtensions = getenv(ExtensionLoader::SKIP_ENV);
        putenv(ExtensionLoader::SKIP_ENV);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        Colors::reset();
        Offline::setEnabled(false);
        putenv($this->offline === false ? Offline::ENV : Offline::ENV . "={$this->offline}");
        putenv(ExtensionLoader::SKIP_ENV . ($this->skipExtensions === false ? '' : "={$this->skipExtensions}"));
    }

    private function app(): Application
    {
        $app = new Application('test', '1.0', fn (int $exitCode = 0) => $exitCode);
        $app->io(new Interactor(null, $this->file));
        $test = $this;
        $app->add(new class ('test:run', $test) extends AbstractCommand {
            public function __construct(string $name, private readonly ApplicationGlobalOptionsTest $test)
            {
                parent::__construct($name);
            }

            public function execute(): void
            {
                $this->test->record([
                    'basePath' => $this->app()->globalOptions()->value('basePath'),
                    'verbosity' => $this->verbosity(),
                    'values' => $this->values(false),
                ]);
            }
        });
        return $app;
    }

    public function record(array $ran): void
    {
        $this->ran = $ran;
    }

    public function testTheStandardOptions(): void
    {
        $options = $this->app()->globalOptions()->options();
        $this->assertSame(
            ['--base-path', '--color', '--debug', '--offline', '--skip-extensions', '--verbosity', '--quiet', '--verbose', '--nested'],
            array_map(fn (GlobalOption $option) => $option->long(), $options)
        );
        $byName = array_combine(array_map(fn (GlobalOption $option) => $option->name(), $options), $options);
        $this->assertSame('OMEKA_S_CLI_OFFLINE', $byName['offline']->env());
        $this->assertTrue($byName['nested']->isHidden());
        $this->assertTrue($byName['verbose']->isRepeatable());
        $this->assertSame('-b', $byName['basePath']->short());
    }

    public function testSkipExtensions(): void
    {
        $app = $this->app();
        $this->assertFalse($app->globalOptions()->value('skipExtensions'));
        $app->globalOptions()->parse(['omeka-s-cli', 'test:run', '--skip-extensions']);
        $this->assertTrue($app->globalOptions()->value('skipExtensions'));

        putenv(ExtensionLoader::SKIP_ENV . '=1');
        $this->assertTrue($this->app()->globalOptions()->value('skipExtensions'));

        $option = array_values(array_filter(
            $app->globalOptions()->options(),
            fn (GlobalOption $option) => $option->name() === 'skipExtensions'
        ))[0];
        $this->assertStringEndsWith(
            '(also: ' . ExtensionLoader::SKIP_ENV . '=1)',
            (new HelpWriter(new Writer($this->file)))->globalOptionDescription($option)
        );
    }

    public static function verbosities(): array
    {
        return [
            'nothing' => [[], 2],
            '-v' => [['-v'], 3],
            '-vv' => [['-vv'], 4],
            '-vvv' => [['-vvv'], 4],
            '-q' => [['-q'], 0],
            '-q -v' => [['-q', '-v'], 0],
            '-v -q' => [['-v', '-q'], 0],
            '-q --verbosity 3' => [['-q', '--verbosity', '3'], 0],
            '--verbosity 1 -v' => [['--verbosity', '1', '-v'], 2],
            '-v --verbosity 1' => [['-v', '--verbosity', '1'], 2],
            '--verbosity 9' => [['--verbosity', '9'], 4],
            '--verbosity 0 -v' => [['--verbosity', '0', '-v'], 1],
        ];
    }

    #[DataProvider('verbosities')]
    public function testTheVerbosity(array $flags, int $level): void
    {
        $this->app()->handle(['omeka-s-cli', 'test:run', ...$flags]);
        $this->assertSame($level, $this->ran['verbosity']);
    }

    public function testGlobalOptionsBeforeTheCommandName(): void
    {
        $this->app()->handle(['omeka-s-cli', '-q', 'test:run']);
        $this->assertSame(0, $this->ran['verbosity']);
    }

    public function testTheCommandNeverSeesGlobalFlags(): void
    {
        $exitCode = $this->app()->handle(['omeka-s-cli', 'test:run', '-b', '/srv/o', '--offline']);
        $this->assertSame(0, $exitCode);
        $this->assertSame('/srv/o', $this->ran['basePath']);
        $this->assertArrayNotHasKey('basePath', $this->ran['values']);
        $this->assertArrayNotHasKey('offline', $this->ran['values']);
        $this->assertTrue(Offline::isEnabled());
    }

    public function testTheColorModeIsApplied(): void
    {
        $this->app()->handle(['omeka-s-cli', 'test:run', '--color', 'never']);
        $this->assertSame(ColorMode::Never, Colors::mode());
        // the last one wins, the equals form included
        $this->app()->handle(['omeka-s-cli', '--color', 'never', 'test:run', '--color=always']);
        $this->assertSame(ColorMode::Always, Colors::mode());
        $this->app()->handle(['omeka-s-cli', 'test:run']);
        $this->assertSame(ColorMode::Auto, Colors::mode());
    }

    public function testOfflineFromTheEnvironment(): void
    {
        putenv(Offline::ENV . '=1');
        $this->app()->handle(['omeka-s-cli', 'test:run']);
        $this->assertTrue(Offline::isEnabled());
    }

    public function testAnInvalidGlobalValueFailsBeforeTheCommand(): void
    {
        $exitCode = $this->app()->handle(['omeka-s-cli', 'test:run', '--color', 'pink']);
        $this->assertSame(255, $exitCode);
        $this->assertNull($this->ran);
    }

    public static function invalidColors(): array
    {
        return [
            'unknown' => [['--color', 'sometimes'], "Invalid --color value 'sometimes': use auto, always or never."],
            'empty' => [['--color='], "Invalid --color value '': use auto, always or never."],
            'missing' => [['--color'], "Option '--color' needs a value."],
        ];
    }

    #[DataProvider('invalidColors')]
    public function testAnInvalidColorIsRefused(array $flags, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $this->app()->globalOptions()->parse(['omeka-s-cli', 'test:run', ...$flags]);
    }

    public function testACommandDeclaringAGlobalFlagIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("Command 'test:bucket' is refused: it declares -b, a global option.");
        $this->app()->add(new class ('test:bucket') extends AbstractCommand {
            public function __construct(string $name)
            {
                parent::__construct($name);
                $this->option('-b --bucket', 'Bucket');
            }
        });
    }

    public function testGlobalOptionAddsToTheRegistry(): void
    {
        $app = $this->app()->globalOption('--dry', 'Dry');
        $this->assertFalse($app->globalOptions()->value('dry'));
        $app->handle(['omeka-s-cli', 'test:run', '--dry']);
        $this->assertTrue($app->globalOptions()->value('dry'));
        $this->assertNotNull($this->ran);
    }
}
