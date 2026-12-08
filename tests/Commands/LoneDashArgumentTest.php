<?php
namespace Tests\Commands;

use OSC\Commands\AbstractCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** A lone '-' is an argument (by convention: standard input or output), not an option. */
#[CoversClass(AbstractCommand::class)]
class LoneDashArgumentTest extends TestCase
{
    private function command(): AbstractCommand
    {
        $command = new class ('test:import') extends AbstractCommand {
            public function __construct(string $name)
            {
                parent::__construct($name);
                $this->argument('<source>', 'A file, or - for standard input');
                $this->option('--dry-run', 'Change nothing', 'boolval', false);
            }

            public function execute(): void
            {
            }
        };
        // adhocore shows help and exits for an unknown option: fail the test instead of ending the run
        return $command->onExit(fn () => throw new \RuntimeException('help shown'));
    }

    public function testALoneDashIsAnArgument(): void
    {
        $command = $this->command();
        $command->parse(['omeka-s-cli', '-']);
        $this->assertSame('-', $command->values()['source']);
    }

    public function testOptionsAfterTheDashAreStillOptions(): void
    {
        $command = $this->command();
        $command->parse(['omeka-s-cli', '-', '--dry-run']);
        $this->assertSame('-', $command->values()['source']);
        $this->assertTrue($command->values()['dryRun']);
    }

    public function testAnUnknownOptionIsStillRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->command()->parse(['omeka-s-cli', '-x']);
    }
}
