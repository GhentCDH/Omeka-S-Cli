<?php
namespace Tests\Commands\Database;

use OSC\Cli\Reporter;
use OSC\Commands\AbstractCommand;
use OSC\Commands\Database\AbstractDatabaseCommand;
use OSC\Commands\Database\ExportCommand;
use OSC\Helper\Path;
use OSC\Omeka\OmekaContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Omeka\FakeOmekaDir;
use Tests\Support\CommandLine;

#[CoversClass(ExportCommand::class)]
#[CoversClass(AbstractDatabaseCommand::class)]
#[UsesClass(AbstractCommand::class)]
#[UsesClass(OmekaContext::class)]
#[UsesClass(Path::class)]
#[UsesClass(Reporter::class)]
class ExportCommandTest extends TestCase
{
    use FakeOmekaDir;

    protected function tearDown(): void
    {
        $this->removeFakeOmekaDirs();
    }

    /** A fake Omeka S whose database.ini points at a server nothing listens on. */
    private function omekaDir(): string
    {
        $root = $this->fakeOmekaDir();
        mkdir("{$root}/config");
        file_put_contents("{$root}/config/database.ini", "user = \"omeka\"\npassword = \"x\"\ndbname = \"omeka\"\nhost = \"127.0.0.1\"\nport = 1\n");
        return $root;
    }

    private function command(): ExportCommand
    {
        $command = new ExportCommand();
        // adhocore shows help and exits on a parse error: fail the test instead of ending the run
        $command->onExit(fn () => throw new RuntimeException('help shown'));
        return $command;
    }

    public function testTheFileArgumentIsRequired(): void
    {
        $this->expectException(RuntimeException::class);
        CommandLine::parse($this->command(), ['db:export']);
    }

    public function testALoneDashIsTheFile(): void
    {
        $command = CommandLine::parse($this->command(), ['db:export', '-', '--exclude-data', 'log,job']);
        $this->assertSame('-', $command->values()['file']);
        $this->assertSame('log,job', $command->values()['excludeData']);
        $this->assertFalse($command->values()['force']);
    }

    public function testAFileInsideTheOmekaFolderIsRefusedBeforeConnecting(): void
    {
        $root = $this->omekaDir();
        $command = CommandLine::parse($this->command(), ['db:export', '--base-path', $root, "{$root}/files/x.sql"]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            "Refusing to write the dump inside the Omeka S folder ({$root}): it holds password hashes and API keys, "
            . 'and may be served over the web. Write it elsewhere, or use --force.'
        );
        $command->execute("{$root}/files/x.sql");
    }
}
