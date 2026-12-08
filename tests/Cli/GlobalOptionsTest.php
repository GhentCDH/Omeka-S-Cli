<?php
namespace Tests\Cli;

use Ahc\Cli\Input\Command;
use InvalidArgumentException;
use LogicException;
use OSC\Cli\GlobalOption;
use OSC\Cli\GlobalOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(GlobalOptions::class)]
#[CoversClass(GlobalOption::class)]
class GlobalOptionsTest extends TestCase
{
    private string|false $offline;

    protected function setUp(): void
    {
        $this->offline = getenv('OMEKA_S_CLI_OFFLINE');
        putenv('OMEKA_S_CLI_OFFLINE');
    }

    protected function tearDown(): void
    {
        putenv($this->offline === false ? 'OMEKA_S_CLI_OFFLINE' : "OMEKA_S_CLI_OFFLINE={$this->offline}");
    }

    /** A registry with the kinds of options the tests need (the Application declares the real ones). */
    private function registry(): GlobalOptions
    {
        return (new GlobalOptions())
            ->add(new GlobalOption('-b --base-path <path>', 'Base path'))
            ->add(new GlobalOption('--color <when>', 'Colours', default: 'auto', filter: function (string $value): string {
                if (!in_array($value, ['auto', 'always', 'never'], true)) {
                    throw new InvalidArgumentException("Invalid --color value '{$value}': use auto, always or never.");
                }
                return $value;
            }))
            ->add(new GlobalOption('--debug', 'Trace'))
            ->add(new GlobalOption('--offline', 'Offline', env: 'OMEKA_S_CLI_OFFLINE'))
            ->add(new GlobalOption('--verbosity <level>', 'Level', default: 2, filter: fn (string $value): int => (int) $value))
            ->add(new GlobalOption('-q --quiet', 'Quiet'))
            ->add(new GlobalOption('-v --verbose', 'More', isRepeatable: true))
            ->add(new GlobalOption('--nested', 'Nested', isHidden: true));
    }

    private function parsed(array $argv): GlobalOptions
    {
        $options = $this->registry();
        $options->parse($argv);
        return $options;
    }

    public function testGlobalFlagsAreTakenOutAnywhere(): void
    {
        $options = $this->registry();
        $rest = $options->parse(['omeka-s-cli', 'module:list', '-b', '/srv/o', '--json', '--debug']);
        $this->assertSame(['omeka-s-cli', 'module:list', '--json'], $rest);
        $this->assertSame('/srv/o', $options->value('basePath'));
        $this->assertTrue($options->value('debug'));

        $options = $this->registry();
        $rest = $options->parse(['omeka-s-cli', '-b', '/srv/o', '--debug', 'module:list', '--json']);
        $this->assertSame(['omeka-s-cli', 'module:list', '--json'], $rest);
        $this->assertSame('/srv/o', $options->value('basePath'));
        $this->assertTrue($options->value('debug'));
    }

    public function testNothingAfterDoubleDashIsTaken(): void
    {
        $argv = ['omeka-s-cli', 'x:y', '--', '-v', '-b', '/srv/o'];
        $options = $this->registry();
        $this->assertSame($argv, $options->parse($argv));
        $this->assertSame(0, $options->value('verbose'));
        $this->assertNull($options->value('basePath'));
    }

    public function testCombinedShortFlagsAreSplit(): void
    {
        $options = $this->registry();
        $this->assertSame(['omeka-s-cli', 'module:list', '-j'], $options->parse(['omeka-s-cli', 'module:list', '-qj']));
        $this->assertTrue($options->value('quiet'));
    }

    public function testARepeatableSwitchCounts(): void
    {
        $this->assertSame(0, $this->parsed(['x:y'])->value('verbose'));
        $this->assertSame(1, $this->parsed(['x:y', '-v'])->value('verbose'));
        $this->assertSame(2, $this->parsed(['x:y', '-vv'])->value('verbose'));
        $this->assertSame(3, $this->parsed(['x:y', '-v', '--verbose', '-v'])->value('verbose'));
    }

    public function testAPlainSwitchGivenTwiceIsOn(): void
    {
        $this->assertTrue($this->parsed(['x:y', '--debug', '--debug'])->value('debug'));
    }

    public function testTheEqualsFormIsRead(): void
    {
        $this->assertSame('/srv/o', $this->parsed(['x:y', '--base-path=/srv/o'])->value('basePath'));
        $this->assertSame('/srv/o', $this->parsed(['x:y', '-b=/srv/o'])->value('basePath'));
        $this->assertSame('never', $this->parsed(['x:y', '--color=never'])->value('color'));
    }

    public static function missingValues(): array
    {
        return [
            'at the end' => [['x:y', '--color'], "Option '--color' needs a value."],
            'followed by a flag' => [['x:y', '--base-path', '--json'], "Option '--base-path' needs a value."],
        ];
    }

    #[DataProvider('missingValues')]
    public function testAValueOptionNeedsAValue(array $argv, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $this->registry()->parse($argv);
    }

    public function testAFilterRefusesAValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid --color value 'pink': use auto, always or never.");
        $this->registry()->parse(['x:y', '--color', 'pink']);
    }

    public function testAFilterConverts(): void
    {
        $this->assertSame(3, $this->parsed(['x:y', '--verbosity', '3'])->value('verbosity'));
        $this->assertSame(2, $this->parsed(['x:y'])->value('verbosity'));
    }

    public function testTheValueOrder(): void
    {
        $this->assertFalse($this->parsed(['x:y'])->value('offline'));
        putenv('OMEKA_S_CLI_OFFLINE=yes');
        $this->assertTrue($this->parsed(['x:y'])->value('offline'));
        putenv('OMEKA_S_CLI_OFFLINE=0');
        $this->assertFalse($this->parsed(['x:y'])->value('offline'));
        $this->assertTrue($this->parsed(['x:y', '--offline'])->value('offline'));
        $this->assertSame('auto', $this->parsed(['x:y'])->value('color'));
    }

    public static function truthyValues(): array
    {
        return [
            '1' => ['1', true],
            'true' => ['true', true],
            'YES' => ['YES', true],
            'on, padded' => [' on ', true],
            '0' => ['0', false],
            'no' => ['no', false],
            'false' => ['false', false],
            'empty' => ['', false],
        ];
    }

    #[DataProvider('truthyValues')]
    public function testTheTruthyRule(string $value, bool $expected): void
    {
        putenv("OMEKA_S_CLI_OFFLINE={$value}");
        $this->assertSame($expected, $this->parsed(['x:y'])->value('offline'));
    }

    public function testTheEnvironmentIsReadWhenAsked(): void
    {
        $options = $this->parsed(['x:y']);
        $this->assertFalse($options->value('offline'));
        putenv('OMEKA_S_CLI_OFFLINE=1');
        $this->assertTrue($options->value('offline'));
    }

    public function testWasGiven(): void
    {
        $options = $this->parsed(['x:y', '--color', 'never']);
        $this->assertTrue($options->wasGiven('color'));
        $this->assertFalse($options->wasGiven('basePath'));
    }

    public function testArgumentsForAChildProcess(): void
    {
        $options = $this->parsed(['x:y', '--debug', '--color', 'never', '-vv']);
        $this->assertSame(
            ['--base-path', '/srv/o', '--color', 'never', '--debug', '--verbose', '--verbose'],
            $options->arguments(['basePath' => '/srv/o'])
        );

        $this->assertSame(['--quiet'], $this->parsed(['x:y', '-q'])->arguments());
        $this->assertContains('--offline', $this->parsed(['x:y', '--offline'])->arguments());
        putenv('OMEKA_S_CLI_OFFLINE=1');
        $this->assertContains('--offline', $this->parsed(['x:y'])->arguments());
        putenv('OMEKA_S_CLI_OFFLINE');
        $this->assertSame(['--verbosity', '1'], $this->parsed(['x:y', '--verbosity', '1'])->arguments());
        $this->assertContains('--nested', $this->parsed(['x:y'])->arguments(['nested' => true]));
    }

    public function testAFlagIsRegisteredOnce(): void
    {
        $this->expectException(LogicException::class);
        $this->registry()->add(new GlobalOption('-q --quick', 'Quick'));
    }

    public function testARepeatableOptionIsASwitch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new GlobalOption('--level <n>', 'Level', isRepeatable: true);
    }

    public function testARepeatableSwitchHasNoEnvironmentVariable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new GlobalOption('--louder', 'Louder', env: 'LOUDER', isRepeatable: true);
    }

    public function testASpecNeedsALongFlag(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new GlobalOption('-x', 'Short only');
    }

    public function testTheDefinitionIsRead(): void
    {
        $option = new GlobalOption('-b --base-path <path>', 'Base path', env: 'BASE');
        $this->assertSame('basePath', $option->name());
        $this->assertSame('-b', $option->short());
        $this->assertSame('--base-path', $option->long());
        $this->assertSame('<path>', $option->placeholder());
        $this->assertTrue($option->takesValue());
        $this->assertSame('Base path', $option->description());
        $this->assertSame('BASE', $option->env());
        $this->assertNull($option->default());
        $this->assertSame(['-b', '--base-path'], $option->flags());
        $this->assertFalse((new GlobalOption('--debug', 'Trace'))->default());
        $this->assertSame(0, (new GlobalOption('-v --verbose', 'More', isRepeatable: true))->default());
    }

    /** The name is spelled as adhocore spells a command's option name (its toCamelCase()). */
    public function testTheNameIsCamelCase(): void
    {
        $this->assertSame('skipExtensions', (new GlobalOption('--skip-extensions', ''))->name());
        $this->assertSame('dryRun', (new GlobalOption('--dry_run', ''))->name());
    }

    public function testAHiddenOptionIsParsedAndPassedOn(): void
    {
        $options = $this->parsed(['x:y', '--nested']);
        $this->assertTrue($options->value('nested'));
        $nested = array_values(array_filter($options->options(), fn (GlobalOption $o) => $o->name() === 'nested'))[0];
        $this->assertTrue($nested->isHidden());
        $this->assertContains('--nested', $options->flags());
        $this->assertContains('--nested', $options->arguments());
    }

    public function testAnUnknownNameIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->registry()->value('nope');
    }

    public static function declaredOptions(): array
    {
        return [
            'a global short flag' => ['-b --bucket', '-b'],
            'a global long flag' => ['--debug', '--debug'],
            'free flags' => ['-x --extra', null],
        ];
    }

    /** A command may not declare a global option's flag: the registry says which one it took. */
    #[DataProvider('declaredOptions')]
    public function testAssertFlagsFree(string $option, ?string $takenFlag): void
    {
        // without adhocore's own -v, which omeka-s-cli's commands drop too (AbstractCommand::defaults())
        $command = (new Command('demo:list'))->unset('verbosity')->option($option);
        if ($takenFlag !== null) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage("it declares {$takenFlag}, a global option");
        }
        $this->registry()->assertFlagsFree($command);
        $this->addToAssertionCount(1);
    }
}
