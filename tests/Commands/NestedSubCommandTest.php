<?php
namespace Tests\Commands;

use Ahc\Cli\Output\Writer;
use OSC\Cli\Reporter;
use OSC\Commands\AbstractCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\CommandLine;

/** A command run by another command (in process, or in a child process with --nested) shows its info() from -v. */
#[CoversClass(AbstractCommand::class)]
#[UsesClass(Reporter::class)]
class NestedSubCommandTest extends TestCase
{
    private string $messages;

    protected function setUp(): void
    {
        $this->messages = tempnam(sys_get_temp_dir(), 'osc-nested-');
    }

    protected function tearDown(): void
    {
        @unlink($this->messages);
    }

    private function command(): AbstractCommand
    {
        return new class ('test:nested', $this->messages) extends AbstractCommand {
            private Writer $messages;

            public function __construct(string $name, string $file)
            {
                parent::__construct($name);
                $this->messages = new Writer($file);
            }

            protected function messageWriter(): Writer
            {
                return $this->messages;
            }

            public function execute(): void
            {
                $this->info('Selected 1.0');
                $this->success('Done');
            }
        };
    }

    private function messages(): string
    {
        return (string) file_get_contents($this->messages);
    }

    public function testANestedCommandsInfoWaitsForVerbose(): void
    {
        CommandLine::parse($this->command(), ['test:nested'])->nested()->execute();
        $this->assertStringContainsString('Done', $this->messages());
        $this->assertStringNotContainsString('Selected', $this->messages());
    }

    public function testANestedCommandsInfoShowsWithVerbose(): void
    {
        CommandLine::parse($this->command(), ['test:nested', '-v'])->nested()->execute();
        $this->assertStringContainsString('Selected', $this->messages());
    }

    public function testACommandOfItsOwnShowsInfoByDefault(): void
    {
        CommandLine::parse($this->command(), ['test:nested'])->execute();
        $this->assertStringContainsString('Selected', $this->messages());
    }

    public function testTheHiddenFlagNestsTheProcess(): void
    {
        $command = CommandLine::parse($this->command(), ['test:nested', '--nested']);
        $this->assertTrue($command->isNested());
        $command->execute();
        $this->assertStringContainsString('Done', $this->messages());
        $this->assertStringNotContainsString('Selected', $this->messages());
    }
}
