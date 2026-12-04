<?php
namespace Tests\Commands;

use OSC\Commands\AbstractCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A data format option only picks the format; only --quiet silences messages. */
#[CoversClass(AbstractCommand::class)]
class OutputFormatOptionsTest extends TestCase
{
    private function command(): AbstractCommand
    {
        return new class ('test:formats') extends AbstractCommand {
            public function __construct(string $name)
            {
                parent::__construct($name);
                $this->optionJson()->optionTable()->optionCSV()->optionEnv();
            }
            public function execute(): void
            {
            }
        };
    }

    public static function formatFlags(): array
    {
        return [['-j'], ['--json'], ['-t'], ['-c'], ['-e']];
    }

    #[DataProvider('formatFlags')]
    public function testAFormatOptionKeepsTheVerbosity(string $flag): void
    {
        $command = $this->command();
        $command->parse(['omeka-s-cli', $flag]);
        $this->assertSame(AbstractCommand::VERBOSITY_DETAIL, $command->values()['verbosity']);
    }

    public function testQuietStillSilences(): void
    {
        $command = $this->command();
        $command->parse(['omeka-s-cli', '--json', '-q']);
        $this->assertSame(AbstractCommand::VERBOSITY_QUIET, $command->values()['verbosity']);
    }
}
