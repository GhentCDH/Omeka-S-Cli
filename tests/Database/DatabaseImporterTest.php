<?php
namespace Tests\Database;

use Ahc\Cli\Output\Writer;
use OSC\Cli\Reporter;
use OSC\Database\ClientTools;
use OSC\Database\DatabaseImporter;
use OSC\Database\DropStatements;
use OSC\Database\EmptiedDatabaseMessage;
use OSC\Database\DumpCompatibility;
use OSC\Database\DumpFile;
use OSC\Database\DumpLines;
use OSC\Database\LinePiece;
use OSC\Helper\Config\DatabaseConfig;
use OSC\Helper\Path;
use OSC\Helper\ProcessResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DatabaseImporter::class)]
#[UsesClass(ClientTools::class)]
#[UsesClass(DumpCompatibility::class)]
#[UsesClass(DropStatements::class)]
#[UsesClass(EmptiedDatabaseMessage::class)]
#[UsesClass(DumpFile::class)]
#[UsesClass(DumpLines::class)]
#[UsesClass(LinePiece::class)]
#[UsesClass(DatabaseConfig::class)]
#[UsesClass(Path::class)]
#[UsesClass(ProcessResult::class)]
#[UsesClass(Reporter::class)]
class DatabaseImporterTest extends TestCase
{
    private const CLIENT = '/usr/bin/mariadb';

    private const SANDBOX = "/*M!999999\\- enable the sandbox mode */ \n";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/db_importer_' . uniqid();
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        Path::removeFolder($this->dir);
    }

    /** @return array{FakeProcessRunner, string} the runner, and the messages */
    private function import(string $sql, ?string $databaseInStatements, FakeDatabase $database): array
    {
        $runner = (new FakeProcessRunner())->answerHelp(self::CLIENT, "  --sandbox  Disallow commands that access the file system\n");
        file_put_contents("{$this->dir}/dump.sql", $sql);
        $messages = "{$this->dir}/messages";
        $importer = new DatabaseImporter(
            $database,
            new ClientTools('/usr/bin/mariadb-dump', self::CLIENT, $runner),
            DatabaseConfig::fromValues('omeka', 'omeka', 'secret', 'db'),
            new Reporter(new Writer($messages), fn (): int => Reporter::DETAIL)
        );
        $importer->import(DumpFile::open("{$this->dir}/dump.sql"), $databaseInStatements);
        return [$runner, (string) @file_get_contents($messages)];
    }

    private function clientInput(FakeProcessRunner $runner): string
    {
        $runs = array_values(array_filter($runner->runs, fn (array $run) => $run['argv'][0] === self::CLIENT && $run['argv'][1] !== '--help'));
        $this->assertCount(1, $runs);
        return $runs[0]['input'];
    }

    public function testTheDropsAreTheClientsFirstInput(): void
    {
        $database = new FakeDatabase(['item', 'osc_leftover'], ['osc_view']);
        [$runner, $messages] = $this->import(self::SANDBOX . "CREATE TABLE t (id int);\n", null, $database);

        $input = $this->clientInput($runner);
        $this->assertStringStartsWith($database->dropStatements()->sql, $input);
        $this->assertStringEndsWith(self::SANDBOX . "CREATE TABLE t (id int);\n", $input);
        $this->assertStringContainsString("Emptied database 'omeka': 2 table(s), 1 view(s), 0 routine(s), 0 event(s) dropped.", $messages);
        $this->assertGreaterThan(strpos($messages, 'Load '), strpos($messages, 'Emptied database'));
    }

    public function testAClientThatFailsReportsNothingDropped(): void
    {
        $runner = (new FakeProcessRunner())->answer(fn (array $argv) => $argv[0] === self::CLIENT && $argv[1] !== '--help', '', 1, "Can't connect");
        file_put_contents("{$this->dir}/dump.sql", "CREATE TABLE t (id int);\n");
        $messages = "{$this->dir}/messages";
        $importer = new DatabaseImporter(
            new FakeDatabase(),
            new ClientTools('/usr/bin/mariadb-dump', self::CLIENT, $runner),
            DatabaseConfig::fromValues('omeka', 'omeka', 'secret', 'db'),
            new Reporter(new Writer($messages), fn (): int => Reporter::DETAIL)
        );
        try {
            $importer->import(DumpFile::open("{$this->dir}/dump.sql"), null);
            $this->fail('A failing client must throw.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString("Can't connect", $e->getMessage());
        }
        $this->assertStringNotContainsString('Emptied', (string) file_get_contents($messages));
    }

    public function testTheClientGetsTheSandboxLine(): void
    {
        [$runner] = $this->import(self::SANDBOX . "CREATE TABLE t (id int);\nINSERT INTO t VALUES (1);\n", null, new FakeDatabase());
        $this->assertStringEndsWith(self::SANDBOX . "CREATE TABLE t (id int);\nINSERT INTO t VALUES (1);\n", $this->clientInput($runner));
        $this->assertContains('--sandbox', $runner->toolRuns()[0]);
    }

    public function testTheDumpsDatabaseStatementsAreLeftOut(): void
    {
        $sql = self::SANDBOX . "CREATE DATABASE /*!32312 IF NOT EXISTS*/ `osc_probe`;\nUSE `osc_probe`;\nCREATE TABLE t (id int);\n";
        [$runner] = $this->import($sql, 'osc_probe', new FakeDatabase());
        $this->assertStringEndsWith(self::SANDBOX . "\n\nCREATE TABLE t (id int);\n", $this->clientInput($runner));
        $this->assertStringNotContainsString('USE ', $this->clientInput($runner));
    }
}
