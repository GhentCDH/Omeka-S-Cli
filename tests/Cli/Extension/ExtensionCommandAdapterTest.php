<?php
namespace Tests\Cli\Extension;

use Ahc\Cli\Application;
use Ahc\Cli\Output\Writer;
use OSC\Cli\Colors;
use OSC\Cli\Extension\ExtensionCommandAdapter;
use OSC\Cli\Extension\ExtensionContext;
use OSC\Cli\Extension\ExtensionDefinition;
use OSC\Cli\Extension\ExtensionInput;
use OSC\Cli\Extension\ExtensionOption;
use OSC\Cli\Extension\ExtensionReporter;
use OSC\Extension\Command;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;
use OSC\Extension\OutputFormat;
use OSC\Omeka\OmekaInstance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** An extension command configured and run through closures; it keeps what execute() got. */
final class FakeExtension implements Command
{
    public ?Input $input = null;
    public ?Context $context = null;

    public function __construct(private \Closure $configure, private ?\Closure $execute = null)
    {
    }

    public function configure(Definition $definition): void
    {
        ($this->configure)($definition);
    }

    public function execute(Input $input, Context $context): int
    {
        $this->input = $input;
        $this->context = $context;
        return $this->execute ? ($this->execute)($input, $context) : 0;
    }
}

#[CoversClass(ExtensionCommandAdapter::class)]
#[CoversClass(ExtensionDefinition::class)]
#[CoversClass(ExtensionContext::class)]
#[CoversClass(ExtensionInput::class)]
#[CoversClass(ExtensionReporter::class)]
#[CoversClass(ExtensionOption::class)]
class ExtensionCommandAdapterTest extends TestCase
{
    private string $messages;
    private string $data;
    private string|false $noColor;
    private ?OmekaInstance $instance = null;
    private int $instanceCalls = 0;

    protected function setUp(): void
    {
        $this->messages = tempnam(sys_get_temp_dir(), 'osc-ext-msg-');
        $this->data = tempnam(sys_get_temp_dir(), 'osc-ext-data-');
        $this->noColor = getenv('NO_COLOR');
        putenv('NO_COLOR=1');
    }

    protected function tearDown(): void
    {
        @unlink($this->messages);
        @unlink($this->data);
        Colors::reset();
        putenv($this->noColor === false ? 'NO_COLOR' : "NO_COLOR={$this->noColor}");
    }

    /** The adapter, writing messages and data to temp files, with a counted Omeka S stub. */
    private function adapter(Command $extension): ExtensionCommandAdapter
    {
        $test = $this;
        return new class ($extension, $test) extends ExtensionCommandAdapter {
            public function __construct(Command $extension, private ExtensionCommandAdapterTest $test)
            {
                parent::__construct($extension);
            }
            protected function messageWriter(): Writer
            {
                return new Writer($this->test->messagesFile());
            }
            protected function dataWriter(): Writer
            {
                return new Writer($this->test->dataFile());
            }
            public function getOmekaInstance(): OmekaInstance
            {
                return $this->test->omekaInstance();
            }
        };
    }

    public function messagesFile(): string
    {
        return $this->messages;
    }

    public function dataFile(): string
    {
        return $this->data;
    }

    public function omekaInstance(): OmekaInstance
    {
        $this->instanceCalls++;
        return $this->instance ??= $this->createStub(OmekaInstance::class);
    }

    /** A definition with a file argument, a value option and a switch. */
    private static function fileLevelForce(): \Closure
    {
        return fn (Definition $d) => $d->name('demo:list')
            ->argument('<file>')
            ->option('--level <n>', filter: 'intval')
            ->option('-f --force');
    }

    /** Parse $argv for $extension and run it; returns the extension (holding its input and context). */
    private function runWith(FakeExtension $extension, array $argv): FakeExtension
    {
        $adapter = $this->adapter($extension);
        $adapter->parse(['omeka-s-cli', ...$argv]);
        $adapter->execute();
        return $extension;
    }

    public function testTheNameDescriptionAndUsageAreReplayed(): void
    {
        $adapter = $this->adapter(new FakeExtension(fn (Definition $d) => $d->name('demo:list')
            ->description('List demos')->usage('demo:list')->usage('demo:list -j')));
        $this->assertSame('demo:list', $adapter->name());
        $this->assertSame('List demos', $adapter->desc());
        $this->assertSame('demo:list<eol>demo:list -j', $adapter->usage());
    }

    public function testTheGlobalOptionsAreInherited(): void
    {
        $adapter = $this->adapter(new FakeExtension(fn (Definition $d) => $d->name('demo:list')));
        foreach (['basePath', 'quiet', 'verbosity', 'offline', 'color'] as $name) {
            $this->assertArrayHasKey($name, $adapter->allOptions());
        }
    }

    public function testArgumentsAndOptionsReachTheInput(): void
    {
        $input = $this->runWith(new FakeExtension(self::fileLevelForce()), ['a.txt', '--level', '3'])->input;
        $this->assertSame('a.txt', $input->value('file'));
        $this->assertSame(3, $input->value('level'));
        $this->assertFalse($input->value('force'));
    }

    public function testTheInputHoldsOnlyDeclaredValues(): void
    {
        $configure = self::fileLevelForce();
        $input = $this->runWith(
            new FakeExtension(fn (Definition $d) => $configure($d)->outputFormats(OutputFormat::Json)),
            ['a.txt', '-q', '-j']
        )->input;
        $this->assertSame(['file', 'level', 'force'], array_keys($input->values()));
    }

    /** A lone '-' (standard input, by convention) reaches the extension as the argument's value. */
    public function testALoneDashReachesTheInput(): void
    {
        $extension = new FakeExtension(fn (Definition $d) => $d->name('demo:import')->argument('<source>'));
        $adapter = $this->adapter($extension);
        // adhocore shows help and exits for an unknown option: fail the test instead of ending the run
        $adapter->onExit(fn () => throw new \RuntimeException('help shown'));
        $adapter->parse(['omeka-s-cli', '-']);
        $adapter->execute();
        $this->assertSame('-', $extension->input->value('source'));
    }

    public function testAnUndeclaredNameThrows(): void
    {
        $input = $this->runWith(new FakeExtension(self::fileLevelForce()), ['a.txt'])->input;
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown argument or option 'verbosity'; this command declares: file, level, force.");
        $input->value('verbosity');
    }

    public function testAValueOptionLeftOutIsItsDefault(): void
    {
        $input = $this->runWith(new FakeExtension(self::fileLevelForce()), ['a.txt'])->input;
        $this->assertNull($input->value('level'));
    }

    public function testAValueOptionWithoutItsValueIsRefused(): void
    {
        $adapter = $this->adapter(new FakeExtension(self::fileLevelForce()));
        $adapter->parse(['omeka-s-cli', 'a.txt', '--level']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Option '--level' needs a value.");
        $adapter->execute();
    }

    public function testASwitchDoesNotTakeTheNextArgument(): void
    {
        $input = $this->runWith(new FakeExtension(self::fileLevelForce()), ['-f', 'a.txt'])->input;
        $this->assertTrue($input->value('force'));
        $this->assertSame('a.txt', $input->value('file'));
    }

    public function testAnOptionalValueGivenBareIsTrue(): void
    {
        $extension = new FakeExtension(fn (Definition $d) => $d->name('demo:list')->option('--since [date]'));
        $this->assertTrue($this->runWith($extension, ['--since'])->input->value('since'));
        $extension = new FakeExtension(fn (Definition $d) => $d->name('demo:list')->option('--since [date]'));
        $this->assertSame('2026-01-01', $this->runWith($extension, ['--since', '2026-01-01'])->input->value('since'));
    }

    /** adhocore gives --no-x/--with-x options inverted values and strips no-/with- from names (even mid-word). */
    public function testNoAndWithInAFlagAreJustWords(): void
    {
        $configure = fn (Definition $d) => $d->name('demo:list')->option('--no-cache')->option('--know-how [h]');
        $input = $this->runWith(new FakeExtension($configure), ['--no-cache', '--know-how', 'x'])->input;
        $this->assertSame(['noCache' => true, 'knowHow' => 'x'], $input->values());
        $this->assertFalse($this->runWith(new FakeExtension($configure), [])->input->value('noCache'));
    }

    public function testASwitchIgnoresItsDefault(): void
    {
        $configure = fn (Definition $d) => $d->name('demo:list')->option('-f --force', default: true);
        $this->assertFalse($this->runWith(new FakeExtension($configure), [])->input->value('force'));
        $this->assertTrue($this->runWith(new FakeExtension($configure), ['-f'])->input->value('force'));
    }

    public function testARepeatingOptionIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(FakeExtension::class . ": option '--tag <t...>' takes one value; only an argument can repeat, e.g. '[tag...]'.");
        $this->adapter(new FakeExtension(fn (Definition $d) => $d->name('demo:list')->option('--tag <t...>')));
    }

    public function testTheLastArgumentCanRepeat(): void
    {
        $configure = fn (Definition $d) => $d->name('demo:list')->argument('<file>')->argument('[files...]');
        $input = $this->runWith(new FakeExtension($configure), ['a', 'b', 'c'])->input;
        $this->assertSame(['file' => 'a', 'files' => ['b', 'c']], $input->values());
    }

    public function testTheSpecCanBeANamedArgument(): void
    {
        $configure = fn (Definition $d) => $d->name('demo:list')->argument(spec: '<file>')->option(spec: '--level <n>');
        $input = $this->runWith(new FakeExtension($configure), ['a.txt', '--level', '2'])->input;
        $this->assertSame(['file' => 'a.txt', 'level' => '2'], $input->values());
    }

    public static function reservedArgumentNames(): array
    {
        $names = ['help', 'version', 'verbose', 'verbosity', 'basePath', 'quiet', 'offline', 'color', 'json', 'table', 'csv'];
        return array_combine($names, array_map(fn ($name) => [$name], $names));
    }

    /** The names the package README lists as reserved for arguments. */
    #[DataProvider('reservedArgumentNames')]
    public function testAReservedArgumentNameIsRefused(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(FakeExtension::class, '/') . ':/');
        $this->adapter(new FakeExtension(fn (Definition $d) => $d->name('demo:list')
            ->outputFormats(OutputFormat::Json, OutputFormat::Table, OutputFormat::Csv)->argument("[{$name}]")));
    }

    /** A format the command does not offer is not chosen by an argument or option of that name. */
    public function testAnOwnTableOrCsvValueIsNotAFormat(): void
    {
        $chosen = null;
        $extension = new FakeExtension(
            fn (Definition $d) => $d->name('db:dump')->outputFormats(OutputFormat::Json)
                ->argument('[csv]')->option('--table <name>'),
            function (Input $i, Context $c) use (&$chosen) {
                $chosen = $c->output()->format(OutputFormat::Json);
                return 0;
            }
        );
        $input = $this->runWith($extension, ['out.csv', '--table', 'items'])->input;
        $this->assertSame(OutputFormat::Json, $chosen);
        $this->assertSame(['csv' => 'out.csv', 'table' => 'items'], $input->values());
    }

    /** A filter returning a bool must not stop the option from taking its value. */
    public function testAFilterReturningABoolStillTakesTheValue(): void
    {
        $configure = fn (Definition $d) => $d->name('demo:list')->argument('[file]')
            ->option('--enabled <yn>', filter: fn ($value) => $value === 'yes');
        $input = $this->runWith(new FakeExtension($configure), ['--enabled', 'no', 'f.txt'])->input;
        $this->assertSame(['file' => 'f.txt', 'enabled' => false], $input->values());
        $input = $this->runWith(new FakeExtension($configure), ['--enabled', 'yes', 'f.txt'])->input;
        $this->assertSame(['file' => 'f.txt', 'enabled' => true], $input->values());
    }

    public function testADefaultIsNeitherFilteredNorRefused(): void
    {
        $configure = fn (Definition $d) => $d->name('demo:list')
            ->option('--mode <m>', default: true)->option('--level <n>', filter: 'intval', default: 'low');
        $input = $this->runWith(new FakeExtension($configure), [])->input;
        $this->assertSame(['mode' => true, 'level' => 'low'], $input->values());
    }

    public function testAnOptionalValueGivenBareIsNotFiltered(): void
    {
        $configure = fn (Definition $d) => $d->name('demo:list')->option('--since [date]', filter: 'strtoupper');
        $this->assertTrue($this->runWith(new FakeExtension($configure), ['--since'])->input->value('since'));
        $this->assertSame('ABC', $this->runWith(new FakeExtension($configure), ['--since', 'abc'])->input->value('since'));
    }

    public function testTheDefaultShowsInHelp(): void
    {
        $adapter = $this->adapter(new FakeExtension(fn (Definition $d) => $d->name('demo:list')
            ->option('--level <n>', 'The level', 'intval', 3)));
        $this->assertSame('<n> The level [default: 3]', $adapter->allOptions()['level']->desc(true));
    }

    public function testASwitchIsTrueWhenGivenWhateverFollows(): void
    {
        $configure = fn (Definition $d) => $d->name('demo:list')->argument('[file]')->option('-f --force');
        $input = $this->runWith(new FakeExtension($configure), ['--force', '0'])->input;
        $this->assertSame(['file' => '0', 'force' => true], $input->values());
    }

    public function testAnOptionWithoutAFlagIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(FakeExtension::class . ": option 'level <n>' has no flag.");
        $this->adapter(new FakeExtension(fn (Definition $d) => $d->name('demo:list')->option('level <n>')));
    }

    public function testTheValuesFollowTheDeclarationOrder(): void
    {
        $configure = fn (Definition $d) => $d->name('demo:list')->option('-f --force')->argument('[file]')->option('--level <n>');
        $input = $this->runWith(new FakeExtension($configure), ['a.txt'])->input;
        $this->assertSame(['force', 'file', 'level'], array_keys($input->values()));
    }

    public function testHelpShowsWhatAnOptionTakes(): void
    {
        $adapter = $this->adapter(new FakeExtension(fn (Definition $d) => $d->name('demo:list')
            ->option('-l --level <n>', 'The level')->option('--since [date]')->option('-f --force', 'Force it')));
        $this->assertSame('<n> The level', $adapter->allOptions()['level']->desc());
        $this->assertSame('[date]', $adapter->allOptions()['since']->desc());
        $this->assertSame('Force it', $adapter->allOptions()['force']->desc());
    }

    public function testTheFormatFlagsReachTheOutput(): void
    {
        $extension = new FakeExtension(
            fn (Definition $d) => $d->name('demo:list')->outputFormats(OutputFormat::Json, OutputFormat::Table),
            function (Input $i, Context $c) {
                $c->output()->formatted([['a' => 1]], OutputFormat::Json);
                return 0;
            }
        );
        $this->runWith($extension, ['-t']);
        $data = (string) file_get_contents($this->data);
        $this->assertStringContainsString('A', $data);
        $this->assertStringContainsString('1', $data);
        $this->assertStringNotContainsString('{', $data);
    }

    public function testMessagesGoToTheReporter(): void
    {
        $extension = new FakeExtension(fn (Definition $d) => $d->name('demo:list'), function (Input $i, Context $c) {
            $c->reporter()->warning('careful');
            return 0;
        });
        $this->runWith($extension, []);
        $this->assertStringContainsString('careful', (string) file_get_contents($this->messages));

        $extension = new FakeExtension(fn (Definition $d) => $d->name('demo:list'), function (Input $i, Context $c) {
            $c->reporter()->warning('hidden');
            $c->reporter()->error('bad');
            return 0;
        });
        $this->runWith($extension, ['-q']);
        $written = (string) file_get_contents($this->messages);
        $this->assertStringContainsString('bad', $written);
        $this->assertStringNotContainsString('hidden', $written);
    }

    public function testOmekaIsTheInstalledInstance(): void
    {
        $context = $this->runWith(new FakeExtension(fn (Definition $d) => $d->name('demo:list')), [])->context;
        $this->assertSame(0, $this->instanceCalls);
        $this->assertSame($this->omekaInstance(), $context->omeka());
    }

    public function testTheExitCodeIsPassedOn(): void
    {
        $app = new Application('test', '0.0.0', fn ($code = 0) => $code);
        $app->add($this->adapter(new FakeExtension(self::fileLevelForce(), fn () => 3)));
        $this->assertSame(3, $app->handle(['omeka-s-cli', 'demo:list', 'a.txt']));
    }

    public function testANamelessCommandIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(FakeExtension::class . ' declares no command name.');
        $this->adapter(new FakeExtension(fn (Definition $d) => $d->description('No name')));
    }

    public static function takenFlags(): array
    {
        return [
            'global short' => ['-b --bucket <b>', '-b', false],
            'global quiet' => ['-q --quick', '-q', false],
            'debug' => ['--debug', '--debug', false],
            'skip extensions' => ['--skip-extensions', '--skip-extensions', false],
            'format flag' => ['-j --jobs', '-j', true],
            'own option' => ['-l --limit <n>', '-l', false],
        ];
    }

    #[DataProvider('takenFlags')]
    public function testATakenFlagIsRefused(string $raw, string $flag, bool $offersJson): void
    {
        $configure = function (Definition $d) use ($raw, $offersJson) {
            $d->name('demo:list')->option('-l --level <n>')->option($raw);
            if ($offersJson) {
                $d->outputFormats(OutputFormat::Json);
            }
        };
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(FakeExtension::class . ": option '{$raw}' uses {$flag}, which is already taken.");
        $this->adapter(new FakeExtension($configure));
    }

    public function testAnAdhocoreDefinitionErrorNamesTheClass(): void
    {
        try {
            $this->adapter(new FakeExtension(fn (Definition $d) => $d->name('demo:list')->argument('[version]')));
            $this->fail('No exception');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringStartsWith(FakeExtension::class, $e->getMessage());
            $this->assertStringContainsString('version', $e->getMessage());
        }
    }
}
