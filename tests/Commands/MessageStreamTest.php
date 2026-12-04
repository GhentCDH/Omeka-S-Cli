<?php
namespace Tests\Commands;

use Ahc\Cli\IO\Interactor;
use Ahc\Cli\Output\Writer;
use OSC\Cli\Reporter;
use OSC\Commands\AbstractCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/** Messages go to the message writer (stderr), data to the command's io (stdout). */
#[CoversClass(AbstractCommand::class)]
#[UsesClass(Reporter::class)]
class MessageStreamTest extends TestCase
{
    private string $dataFile;
    private string $messageFile;

    protected function setUp(): void
    {
        $this->dataFile = tempnam(sys_get_temp_dir(), 'osc-data-');
        $this->messageFile = tempnam(sys_get_temp_dir(), 'osc-messages-');
    }

    protected function tearDown(): void
    {
        @unlink($this->dataFile);
        @unlink($this->messageFile);
    }

    private function command(): AbstractCommand
    {
        return new class ('test:streams', $this->dataFile, $this->messageFile) extends AbstractCommand {
            private Interactor $interactor;
            private Writer $messages;
            public function __construct(string $name, string $dataFile, string $messageFile)
            {
                parent::__construct($name);
                $this->interactor = new Interactor(null, $dataFile);
                $this->messages = new Writer($messageFile);
            }
            protected function io(): Interactor
            {
                return $this->interactor;
            }
            protected function messageWriter(): Writer
            {
                return $this->messages;
            }
            public function execute(): void
            {
            }
        };
    }

    public function testMessagesGoToTheMessageWriterAndDataToStdout(): void
    {
        $command = $this->command();
        $command->note('n', true);
        $command->info('i', true);
        $command->warn('w', true);
        $command->ok('o', true);
        $command->error('e', true);
        $command->section('S');
        $command->heading('H');
        $command->echo('data', true);

        $this->assertSame("data\n", file_get_contents($this->dataFile));
        $messages = (string) file_get_contents($this->messageFile);
        foreach (['n', 'i', 'w', 'o', 'e', 'S', 'H'] as $text) {
            $this->assertStringContainsString($text, $messages);
        }
        $this->assertStringNotContainsString('data', $messages);
    }

    public function testDebugNeedsVerbose(): void
    {
        $command = $this->command();
        $command->debug('d', true);
        $this->assertSame('', file_get_contents($this->messageFile));

        $command->parse(['omeka-s-cli', '-v']);
        $command->debug('d', true);
        $this->assertStringContainsString('d', (string) file_get_contents($this->messageFile));
    }
}
