<?php
namespace Tests\Commands;

use OSC\Commands\AbstractCommand;
use OSC\Commands\Config\ModulesCommand;
use OSC\Extension\OutputFormat;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A data format option only picks the format; only --quiet silences messages. */
#[CoversClass(AbstractCommand::class)]
#[CoversClass(ModulesCommand::class)]
class OutputFormatOptionsTest extends TestCase
{
    private function command(): AbstractCommand
    {
        return $this->offering(OutputFormat::Json, OutputFormat::Table, OutputFormat::Csv);
    }

    /** A command offering the given formats through outputFormats(). */
    private function offering(OutputFormat ...$formats): AbstractCommand
    {
        $command = new class ('test:offered') extends AbstractCommand {
            public function execute(): void
            {
            }
        };
        return $command->outputFormats(...$formats);
    }

    public static function chosenFormats(): array
    {
        return [
            '-j' => ['-j', OutputFormat::Json],
            '--json' => ['--json', OutputFormat::Json],
            '-t' => ['-t', OutputFormat::Table],
            '-c' => ['-c', OutputFormat::Csv],
        ];
    }

    #[DataProvider('chosenFormats')]
    public function testAFormatFlagPicksTheFormat(string $flag, OutputFormat $expected): void
    {
        $command = $this->offering(OutputFormat::Json, OutputFormat::Table, OutputFormat::Csv);
        $command->parse(['omeka-s-cli', $flag]);
        $this->assertSame($expected, $command->outputFormat(OutputFormat::Table));
    }

    public function testWithoutAFlagTheDefaultIsUsed(): void
    {
        $command = $this->offering(OutputFormat::Json, OutputFormat::Table);
        $command->parse(['omeka-s-cli']);
        $this->assertSame(OutputFormat::Table, $command->outputFormat(OutputFormat::Table));
        $this->assertNull($command->outputFormat());
    }

    public function testOnlyTheOfferedFormatsAreFlags(): void
    {
        $command = $this->offering(OutputFormat::Json);
        $this->expectExceptionMessage('Option "-t" not registered');
        // adhocore shows help (and exits) for an unknown option when nothing else is set
        $command->parse(['omeka-s-cli', '-j', '-t']);
    }

    public static function formatFlags(): array
    {
        return [['-j'], ['--json'], ['-t'], ['-c']];
    }

    #[DataProvider('formatFlags')]
    public function testAFormatOptionKeepsTheVerbosity(string $flag): void
    {
        $command = $this->command();
        $command->parse(['omeka-s-cli', $flag]);
        $this->assertSame(AbstractCommand::VERBOSITY_DETAIL, $command->values()['verbosity']);
    }

    public function testConfigModulesEnvKeepsTheVerbosity(): void
    {
        $command = new ModulesCommand();
        $command->parse(['omeka-s-cli', '-e']);
        $this->assertTrue($command->values()['env']);
        $this->assertSame(AbstractCommand::VERBOSITY_DETAIL, $command->values()['verbosity']);
    }

    public function testQuietStillSilences(): void
    {
        $command = $this->command();
        $command->parse(['omeka-s-cli', '--json', '-q']);
        $this->assertSame(AbstractCommand::VERBOSITY_QUIET, $command->values()['verbosity']);
    }
}
