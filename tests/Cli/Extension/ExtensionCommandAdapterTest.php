<?php
namespace Tests\Cli\Extension;

use Ahc\Cli\Output\Writer;
use LogicException;
use OSC\Cli\Application;
use OSC\Cli\Colors;
use OSC\Cli\Extension\DefinitionRefused;
use OSC\Cli\Extension\ExtensionCommandAdapter;
use OSC\Cli\Extension\ExtensionContext;
use OSC\Cli\Extension\ExtensionDefinition;
use OSC\Cli\Extension\ExtensionInput;
use OSC\Cli\PlainOption;
use OSC\Cli\Extension\ExtensionReporter;
use OSC\Cli\Interactor;
use OSC\Helper\Offline;
use OSC\Extension\Command;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;
use OSC\Extension\OutputFormat;
use OSC\Omeka\OmekaContext;
use OSC\Omeka\OmekaInstance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\CommandLine;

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
#[CoversClass(PlainOption::class)]
#[CoversClass(DefinitionRefused::class)]
class ExtensionCommandAdapterTest extends TestCase
{
    private string $messages;
    private string $data;
    private string|false $noColor;
    private string|false $offline;
    private ?OmekaInstance $instance = null;
    private int $instanceCalls = 0;

    protected function setUp(): void
    {
        $this->messages = tempnam(sys_get_temp_dir(), 'osc-ext-msg-');
        $this->data = tempnam(sys_get_temp_dir(), 'osc-ext-data-');
        $this->noColor = getenv('NO_COLOR');
        putenv('NO_COLOR=1');
        $this->offline = getenv(Offline::ENV);
        putenv(Offline::ENV);
    }

    protected function tearDown(): void
    {
        @unlink($this->messages);
        @unlink($this->data);
        Colors::reset();
        putenv($this->noColor === false ? 'NO_COLOR' : "NO_COLOR={$this->noColor}");
        putenv($this->offline === false ? Offline::ENV : Offline::ENV . "={$this->offline}");
        Offline::setEnabled(false);
    }

    /** The adapter, writing messages and data to temp files, on an Omeka S context whose instance is a counted stub. */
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
            protected function omekaContext(): OmekaContext
            {
                return $this->test->omekaContext();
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

    /** An Omeka S context that hands out the stub instance, counting the calls. */
    public function omekaContext(): OmekaContext
    {
        $context = $this->createStub(OmekaContext::class);
        $context->method('installedInstance')->willReturnCallback(fn () => $this->omekaInstance());
        return $context;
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
        CommandLine::parse($adapter, [$adapter->name(), ...$argv]);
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
        $application = new Application('omeka-s-cli', 'test');
        $application->io(new Interactor(null, 'php://memory'));
        $application->add($adapter);
        // adhocore shows help and exits for an unknown option: fail the test instead of ending the run
        // (after add(), which hands the command the Application's exit)
        $adapter->onExit(fn () => throw new \RuntimeException('help shown'));
        $adapter->parse([$adapter->name(), '-']);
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
        $this->expectException(DefinitionRefused::class);
        $this->expectExceptionMessage("option '--tag <t...>' takes one value; only an argument can repeat, e.g. '[tag...]'");
        $this->adapter(new FakeExtension(fn (Definition $d) => $d->name('demo:list')->option('--tag <t...>')));
    }

    public function testTheLastArgumentCanRepeat(): void
    {
        $configure = fn (Definition $d) => $d->name('demo:list')->argument('<file>')->argument('[files...]');
        $input = $this->runWith(new FakeExtension($configure), ['a', 'b', 'c'])->input;
        $this->assertSame(['file' => 'a', 'files' => ['b', 'c']], $input->values());
    }

    public function testAnArgumentFilterConvertsTheValue(): void
    {
        $configure = fn (Definition $d) => $d->name('demo:show')->argument('<id>', filter: 'intval');
        $input = $this->runWith(new FakeExtension($configure), ['42'])->input;
        $this->assertSame(42, $input->value('id'));
    }

    public function testAnArgumentFilterConvertsEachRepeatedValue(): void
    {
        $configure = fn (Definition $d) => $d->name('demo:show')->argument('[ids...]', filter: 'intval');
        $input = $this->runWith(new FakeExtension($configure), ['1', '2'])->input;
        $this->assertSame([1, 2], $input->value('ids'));
    }

    public function testALeftOutArgumentKeepsItsDefaultUnfiltered(): void
    {
        $refuse = fn (string $value) => throw new \InvalidArgumentException("filtered {$value}");
        $configure = fn (Definition $d) => $d->name('demo:show')->argument('[n]', filter: $refuse, default: 'x');
        $input = $this->runWith(new FakeExtension($configure), [])->input;
        $this->assertSame('x', $input->value('n'));
    }

    public function testALeftOutRepeatingArgumentGetsItsDefaultAsAList(): void
    {
        // like an unfiltered one: adhocore makes a repeating argument's default a list
        $configure = fn (Definition $d) => $d->name('demo:show')->argument('[ids...]', filter: 'intval', default: 'x');
        $input = $this->runWith(new FakeExtension($configure), [])->input;
        $this->assertSame(['x'], $input->value('ids'));
    }

    public function testAFilteredArgumentsDefaultShowsInHelp(): void
    {
        $configure = fn (Definition $d) => $d->name('demo:show')->argument('[n]', 'How many', 'intval', 3);
        $this->assertSame('How many [default: 3]', $this->adapter(new FakeExtension($configure))->allArguments()['n']->desc(true));
    }

    public function testAnArgumentFilterMayRefuseAValue(): void
    {
        $refuse = fn (string $value) => throw new \InvalidArgumentException('bad');
        $adapter = $this->adapter(new FakeExtension(fn (Definition $d) => $d->name('demo:show')->argument('<id>', filter: $refuse)));
        $adapter->parse(['omeka-s-cli', '42']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('bad');
        $adapter->execute();
    }

    public function testTheSpecCanBeANamedArgument(): void
    {
        $configure = fn (Definition $d) => $d->name('demo:list')->argument(spec: '<file>')->option(spec: '--level <n>');
        $input = $this->runWith(new FakeExtension($configure), ['a.txt', '--level', '2'])->input;
        $this->assertSame(['file' => 'a.txt', 'level' => '2'], $input->values());
    }

    public static function reservedArgumentNames(): array
    {
        $names = ['help', 'version', 'json', 'table', 'csv'];
        return array_combine($names, array_map(fn ($name) => [$name], $names));
    }

    /** The names the package README lists as reserved for arguments. */
    #[DataProvider('reservedArgumentNames')]
    public function testAReservedArgumentNameIsRefused(string $name): void
    {
        $this->expectException(DefinitionRefused::class);
        $this->adapter(new FakeExtension(fn (Definition $d) => $d->name('demo:list')
            ->outputFormats(OutputFormat::Json, OutputFormat::Table, OutputFormat::Csv)->argument("[{$name}]")));
    }

    /** A global option is the Application's: its name is free for an argument of the command. */
    public function testAGlobalOptionNameIsFreeForAnArgument(): void
    {
        $input = $this->runWith(new FakeExtension(fn (Definition $d) => $d->name('demo:list')->argument('[quiet]')), ['x', '-q'])->input;
        $this->assertSame(['quiet' => 'x'], $input->values());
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
        $this->expectException(DefinitionRefused::class);
        $this->expectExceptionMessage("option 'level <n>' has no flag");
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

    public function testHelpShowsAnAlternativesPlaceholderAsWritten(): void
    {
        $adapter = $this->adapter(new FakeExtension(fn (Definition $d) => $d->name('demo:list')
            ->option('--mode <0|1>', 'The mode')->option('-l, --limit [a|b]')));
        $this->assertSame('<0|1> The mode', $adapter->allOptions()['mode']->desc());
        $this->assertSame('[a|b]', $adapter->allOptions()['limit']->desc());
        $this->assertSame('-l', $adapter->allOptions()['limit']->short());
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
        $app->io(new Interactor(null, 'php://memory'));
        $app->add($this->adapter(new FakeExtension(self::fileLevelForce(), fn () => 3)));
        $this->assertSame(3, $app->handle(['omeka-s-cli', 'demo:list', 'a.txt']));
    }

    public function testANamelessCommandIsRefused(): void
    {
        $this->expectException(DefinitionRefused::class);
        $this->expectExceptionMessage('it declares no command name');
        $this->adapter(new FakeExtension(fn (Definition $d) => $d->description('No name')));
    }

    public static function takenFlags(): array
    {
        return [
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
        $this->expectException(DefinitionRefused::class);
        $this->expectExceptionMessage("option '{$raw}' uses {$flag}, which is already taken");
        $this->adapter(new FakeExtension($configure));
    }

    public static function globalFlags(): array
    {
        return [
            'short' => ['-b --bucket <b>', '-b'],
            'quiet' => ['-q --quick', '-q'],
            'long' => ['--debug', '--debug'],
        ];
    }

    /** A global flag is the Application's: adding a command that declares one is refused. */
    #[DataProvider('globalFlags')]
    public function testAGlobalFlagIsRefusedWhenAdded(string $raw, string $flag): void
    {
        $adapter = $this->adapter(new FakeExtension(fn (Definition $d) => $d->name('demo:list')->option($raw)));
        $app = new Application('test');
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("Command 'demo:list' is refused: it declares {$flag}, a global option.");
        $app->add($adapter);
    }

    /** adhocore's refusal is the reason as is: discovery names the module and class. */
    public function testAnAdhocoreDefinitionErrorIsRefused(): void
    {
        try {
            $this->adapter(new FakeExtension(fn (Definition $d) => $d->name('demo:list')->argument('[version]')));
            $this->fail('No exception');
        } catch (DefinitionRefused $e) {
            $this->assertStringContainsString('version', $e->getMessage());
            $this->assertStringNotContainsString(FakeExtension::class, $e->getMessage());
        }
    }

    public static function offlineLines(): array
    {
        return [
            'given' => [['--offline'], null, true],
            'not given' => [[], null, false],
            'from the environment' => [[], '1', true],
        ];
    }

    #[DataProvider('offlineLines')]
    public function testTheContextKnowsOfflineMode(array $flags, ?string $env, bool $isOffline): void
    {
        if ($env !== null) {
            putenv(Offline::ENV . "={$env}");
        }
        $extension = new FakeExtension(fn (Definition $d) => $d->name('demo:run'));
        $this->runWith($extension, $flags);
        $this->assertSame($isOffline, $extension->context->isOffline());
    }

    /** The global options are the Application's, so their names are free for an extension's arguments. */
    public function testAnArgumentMayBeNamedLikeAGlobalOption(): void
    {
        $extension = new FakeExtension(fn (Definition $d) => $d->name('demo:run')->argument('<offline>')->argument('[verbose]'));
        $this->runWith($extension, ['yes', 'loud']);
        $this->assertSame(['offline' => 'yes', 'verbose' => 'loud'], $extension->input->values());
    }
}

