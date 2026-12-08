<?php
namespace Tests\Cli;

use OSC\Cli\Application;
use OSC\Cli\Colors;
use OSC\Cli\GlobalOption;
use OSC\Cli\HelpWriter;
use OSC\Cli\Interactor;
use OSC\Cli\PlainOption;
use OSC\Commands\AbstractCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** Help lists a command's own options, then the global options in their own section. */
#[CoversClass(HelpWriter::class)]
#[CoversClass(AbstractCommand::class)]
#[CoversClass(Application::class)]
#[CoversClass(PlainOption::class)]
class HelpTest extends TestCase
{
    private string $file;
    private string|false $noColor;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'osc-help-');
        $this->noColor = getenv('NO_COLOR');
        putenv('NO_COLOR=1');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        Colors::reset();
        putenv($this->noColor === false ? 'NO_COLOR' : "NO_COLOR={$this->noColor}");
    }

    private function help(array $argv): string
    {
        $app = new Application('omeka-s-cli', '1.0', fn (int $exitCode = 0) => $exitCode);
        $app->io(new Interactor(null, $this->file));
        $app->add(new class ('test:run') extends AbstractCommand {
            public function __construct(string $name)
            {
                parent::__construct($name, 'Run a test');
                $this->option('--active', 'Only active ones');
            }
        });
        $app->add(new class ('test:bare') extends AbstractCommand {
            public function __construct(string $name)
            {
                parent::__construct($name, 'Nothing to choose');
            }
        });
        $app->handle(['omeka-s-cli', ...$argv]);
        return (string) file_get_contents($this->file);
    }

    public function testACommandsHelpGroupsTheGlobalOptions(): void
    {
        $help = $this->help(['test:run', '--help']);
        $options = strpos($help, 'Options:');
        $global = strpos($help, 'Global options:');
        $this->assertNotFalse($options);
        $this->assertNotFalse($global);
        $this->assertLessThan($global, $options);

        $active = strpos($help, '--active');
        $this->assertGreaterThan($options, $active);
        $this->assertLessThan($global, $active);
        foreach (['--base-path', '--color', '--offline', '--debug', '--verbosity', '--quiet', '--verbose', '--help', '--version'] as $flag) {
            $this->assertSame(1, substr_count($help, "|{$flag}"), $flag);
            $this->assertGreaterThan($global, strpos($help, "|{$flag}"), $flag);
        }
        $this->assertStringNotContainsString('--nested', $help);
        $this->assertStringContainsString('Legend: <required> [optional] variadic...', $help);
    }

    public function testACommandWithoutOptionsSaysSo(): void
    {
        $help = $this->help(['test:bare', '--help']);
        $this->assertMatchesRegularExpression('/^Options:\R  \(n\/a\)/m', $help);
    }

    public function testTheListShowsTheGlobalOptionsOnce(): void
    {
        $help = $this->help([]);
        $this->assertSame(1, substr_count($help, 'Global options:'));
        $this->assertGreaterThan(strpos($help, 'test:run'), strpos($help, 'Global options:'));
        $this->assertGreaterThan(strpos($help, 'Global options:'), strpos($help, 'Run `<command> --help` for specific help'));
    }

    public function testTheEnvironmentVariableIsInTheHelp(): void
    {
        $help = $this->help(['test:run', '--help']);
        $this->assertMatchesRegularExpression('/--offline.*\(also: OMEKA_S_CLI_OFFLINE=1\)/', $help);
    }

    public function testTheGlobalOptionDescription(): void
    {
        $writer = new HelpWriter();
        $this->assertStringStartsWith(
            '<path> ',
            $writer->globalOptionDescription(new GlobalOption('-b --base-path <path>', 'Base path'))
        );
        $this->assertStringEndsWith(
            '(also: X=<when>)',
            $writer->globalOptionDescription(new GlobalOption('--color <when>', 'Colours', env: 'X'))
        );
        $this->assertStringEndsWith(
            '(also: X=1)',
            $writer->globalOptionDescription(new GlobalOption('--offline', 'Offline', env: 'X'))
        );
        $this->assertStringNotContainsString(
            '(also:',
            $writer->globalOptionDescription(new GlobalOption('--debug', 'Trace'))
        );
    }
}
