<?php
namespace Tests\Commands\Database;

use OSC\Cli\Reporter;
use OSC\Commands\AbstractCommand;
use OSC\Commands\Database\AbstractDatabaseCommand;
use OSC\Commands\Database\ImportCommand;
use OSC\Database\DumpFile;
use OSC\Database\DumpLines;
use OSC\Database\LinePiece;
use OSC\Helper\Config\DatabaseConfig;
use OSC\Helper\Path;
use OSC\Omeka\OmekaContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Omeka\FakeOmekaDir;
use Tests\Support\CommandLine;

#[CoversClass(ImportCommand::class)]
#[CoversClass(AbstractDatabaseCommand::class)]
#[UsesClass(AbstractCommand::class)]
#[UsesClass(DatabaseConfig::class)]
#[UsesClass(DumpFile::class)]
#[UsesClass(DumpLines::class)]
#[UsesClass(LinePiece::class)]
#[UsesClass(OmekaContext::class)]
#[UsesClass(Path::class)]
#[UsesClass(Reporter::class)]
class ImportCommandTest extends TestCase
{
    use FakeOmekaDir;

    protected function tearDown(): void
    {
        $this->removeFakeOmekaDirs();
    }

    /** A fake Omeka S whose database.ini points at a server nothing listens on: a connection attempt fails. */
    private function omekaDir(): string
    {
        $root = $this->fakeOmekaDir();
        mkdir("{$root}/config");
        file_put_contents("{$root}/config/database.ini", "user = \"omeka\"\npassword = \"x\"\ndbname = \"omeka\"\nhost = \"127.0.0.1\"\nport = 1\n");
        return $root;
    }

    /** The command as run without a terminal on standard input, whatever runs the tests. */
    private function command(string $root, string $file): ImportCommand
    {
        $command = new class extends ImportCommand {
            protected function isInputATerminal(): bool
            {
                return false;
            }
        };
        $command->onExit(fn () => throw new RuntimeException('help shown'));
        CommandLine::parse($command, ['db:import', '-q', '--base-path', $root, $file]);
        return $command;
    }

    public function testAMissingFileIsRefused(): void
    {
        $root = $this->omekaDir();
        $file = "{$this->emptyTempDir()}/none.sql";
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("The file '{$file}' does not exist.");
        $this->command($root, $file)->execute($file);
    }

    public function testStdinNeedsForce(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Reading the dump from standard input needs --force: the confirmation can't be asked there.");
        $this->command($this->omekaDir(), '-')->execute('-');
    }

    public function testWithoutATerminalForceIsRequired(): void
    {
        $root = $this->omekaDir();
        $file = "{$this->emptyTempDir()}/dump.sql";
        file_put_contents($file, "CREATE TABLE t (id int);\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("db:import replaces the whole database: confirm with --force when it can't ask (no terminal).");
        $this->command($root, $file)->execute($file);
    }

    /** Without a terminal and --force, nothing is read: a large dump is not checked for nothing. */
    public function testTheRefusalComesBeforeReadingTheDump(): void
    {
        $root = $this->omekaDir();
        $file = "{$this->emptyTempDir()}/dump.sql";
        file_put_contents($file, "not a dump\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("db:import replaces the whole database: confirm with --force when it can't ask (no terminal).");
        $this->command($root, $file)->execute($file);
    }
}
