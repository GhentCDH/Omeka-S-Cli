<?php
namespace Tests\Commands\Database;

use OSC\Cli\Reporter;
use OSC\Commands\AbstractCommand;
use OSC\Commands\Database\AbstractDatabaseCommand;
use OSC\Commands\Database\ClearCommand;
use OSC\Database\DatabaseObjects;
use OSC\Database\DropStatements;
use OSC\Database\EmptiedDatabaseMessage;
use OSC\Helper\Config\DatabaseConfig;
use OSC\Helper\Path;
use OSC\Omeka\OmekaContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Database\FakeDatabase;
use Tests\Omeka\FakeOmekaDir;
use Tests\Support\CommandLine;

#[CoversClass(ClearCommand::class)]
#[CoversClass(AbstractDatabaseCommand::class)]
#[UsesClass(AbstractCommand::class)]
#[UsesClass(DatabaseConfig::class)]
#[UsesClass(DropStatements::class)]
#[UsesClass(EmptiedDatabaseMessage::class)]
#[UsesClass(OmekaContext::class)]
#[UsesClass(Path::class)]
#[UsesClass(Reporter::class)]
class ClearCommandTest extends TestCase
{
    use FakeOmekaDir;

    protected function tearDown(): void
    {
        $this->removeFakeOmekaDirs();
    }

    /** db:clear without a terminal on standard input, on a database the test gives it. */
    private function command(DatabaseObjects $database): ClearCommand
    {
        $root = $this->fakeOmekaDir();
        mkdir("{$root}/config");
        file_put_contents("{$root}/config/database.ini", "user = \"omeka\"\npassword = \"x\"\ndbname = \"omeka\"\nhost = \"127.0.0.1\"\nport = 1\n");

        $command = new class ($database) extends ClearCommand {
            public function __construct(private DatabaseObjects $fakeDatabase)
            {
                parent::__construct();
            }

            protected function isInputATerminal(): bool
            {
                return false;
            }

            protected function database(): DatabaseObjects
            {
                return $this->fakeDatabase;
            }
        };
        $command->onExit(fn () => throw new RuntimeException('help shown'));
        CommandLine::parse($command, ['db:clear', '-q', '--base-path', $root]);
        return $command;
    }

    public function testWithoutATerminalForceIsRequired(): void
    {
        $database = new FakeDatabase();
        try {
            $this->command($database)->execute(false);
            $this->fail('db:clear ran without --force and without a terminal');
        } catch (RuntimeException $e) {
            $this->assertSame("db:clear drops everything in the database: confirm with --force when it can't ask (no terminal).", $e->getMessage());
        }
        $this->assertFalse($database->droppedAll);
    }

    public function testWithForceEverythingIsDropped(): void
    {
        $database = new FakeDatabase();
        $this->command($database)->execute(true);
        $this->assertTrue($database->droppedAll);
    }

    public function testAnEmptyDatabaseIsCleared(): void
    {
        $database = new FakeDatabase([]);
        $this->command($database)->execute(true);
        $this->assertTrue($database->droppedAll);
    }
}
