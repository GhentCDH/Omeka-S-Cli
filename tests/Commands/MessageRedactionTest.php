<?php
namespace Tests\Commands;

use Ahc\Cli\Output\Writer;
use OSC\Cli\Reporter;
use OSC\Commands\AbstractCommand;
use OSC\Helper\ResourceFetcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\CommandLine;

/** Messages never show the credentials of a URL, whichever command or helper builds them. */
#[CoversClass(AbstractCommand::class)]
#[UsesClass(ResourceFetcher::class)]
#[UsesClass(Reporter::class)]
class MessageRedactionTest extends TestCase
{
    public function testMessagesHideCredentials(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'osc-out-');
        $command = new class ('test:redaction', $file) extends AbstractCommand {
            private Writer $writer;
            public function __construct(string $name, string $file)
            {
                parent::__construct($name);
                $this->writer = new Writer($file);
            }
            protected function messageWriter(): Writer
            {
                return $this->writer;
            }
            public function execute(): void
            {
            }
        };
        CommandLine::parse($command, ['test:redaction']);
        try {
            $url = 'https://user:secret@example.org/a.zip';
            $command->note("note {$url}");
            $command->info("info {$url}");
            $command->success("ok {$url}");
            $command->warning("warn {$url}");
            $command->error("error {$url}");
            $output = file_get_contents($file);
            $this->assertStringNotContainsString('secret', $output);
            $this->assertSame(5, substr_count($output, 'https://***@example.org/a.zip'));
        } finally {
            unlink($file);
        }
    }
}
