<?php
namespace Tests\Database;

use Ahc\Cli\Output\Writer;
use OSC\Cli\Reporter;
use OSC\Database\ClientTools;
use OSC\Database\DatabaseExporter;
use OSC\Database\DumpTarget;
use OSC\Helper\Config\DatabaseConfig;
use OSC\Helper\Path;
use OSC\Helper\ProcessResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(DatabaseExporter::class)]
#[UsesClass(ClientTools::class)]
#[UsesClass(DumpTarget::class)]
#[UsesClass(DatabaseConfig::class)]
#[UsesClass(Path::class)]
#[UsesClass(ProcessResult::class)]
#[UsesClass(Reporter::class)]
class DatabaseExporterTest extends TestCase
{
    private const DUMP = '/usr/bin/mariadb-dump';

    private const MYSQLDUMP = '/usr/bin/mysqldump';

    private const HELP = "  --ignore-table-data=name\n  --no-tablespaces\n  --routines\n";

    private string $dir;

    private string $messages;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/db_exporter_' . uniqid();
        mkdir($this->dir, 0700);
        $this->messages = "{$this->dir}/messages";
    }

    protected function tearDown(): void
    {
        Path::removeFolder($this->dir);
    }

    /** A runner whose dump tool prints $output, or one line naming its options. */
    private function runner(string $help = self::HELP, ?string $output = null, int $exitCode = 0, string $dumpTool = self::DUMP): FakeProcessRunner
    {
        $runner = (new FakeProcessRunner())->answerHelp($dumpTool, $help);
        $runner->answer(fn (array $argv) => $argv[0] === $dumpTool, $output ?? '', $exitCode, $exitCode === 0 ? '' : 'Access denied');
        return $runner;
    }

    private function export(FakeProcessRunner $runner, array $excludeData = [], ?FakeDatabase $database = null, string $dumpTool = self::DUMP): string
    {
        $database ??= new FakeDatabase(['item', 'job', 'session', 'value']);
        $reporter = new Reporter(new Writer($this->messages), fn (): int => Reporter::DETAIL);
        $exporter = new DatabaseExporter(
            $database,
            new ClientTools($dumpTool, '/usr/bin/mariadb', $runner),
            DatabaseConfig::fromValues('omeka', 'omeka', 'secret', 'db'),
            $reporter
        );
        $path = "{$this->dir}/dump.sql";
        $exporter->export(DumpTarget::toFile($path, false), $excludeData);
        return $path;
    }

    /** @return string[] the options of the one dump run */
    private function dumpOptions(FakeProcessRunner $runner): array
    {
        $runs = $runner->toolRuns();
        $this->assertCount(1, $runs);
        return array_slice($runs[0], 2);
    }

    public function testOneRunDumpsEverythingButTheSessionRows(): void
    {
        $runner = $this->runner();
        $this->export($runner);
        $options = $this->dumpOptions($runner);
        foreach (['--single-transaction', '--quick', '--hex-blob', '--routines', '--triggers', '--default-character-set=utf8mb4', '--no-tablespaces', '--ignore-table-data=omeka.session'] as $option) {
            $this->assertContains($option, $options);
        }
        $this->assertCount(1, preg_grep('/^--ignore-table-data=/', $options));
        $this->assertSame('omeka', end($options), 'The database is the only argument that is not an option.');
        $this->assertSame([], array_values(array_intersect($options, ['item', 'job', 'session', 'value'])));
    }

    public function testOptionalOptionsOnlyWhenSupported(): void
    {
        $runner = $this->runner();
        $this->export($runner);
        $options = $this->dumpOptions($runner);
        $this->assertNotContains('--column-statistics=0', $options);
        $this->assertNotContains('--set-gtid-purged=OFF', $options);
    }

    public function testExcludedTablesAreAdded(): void
    {
        $runner = $this->runner();
        $this->export($runner, ['job']);
        $options = $this->dumpOptions($runner);
        $this->assertContains('--ignore-table-data=omeka.session', $options);
        $this->assertContains('--ignore-table-data=omeka.job', $options);
    }

    public function testAnUnknownExcludedTableIsRefusedBeforeAnyRun(): void
    {
        $runner = $this->runner();
        try {
            $this->export($runner, ['nope', 'job', 'gone']);
            $this->fail('An unknown table must be refused.');
        } catch (RuntimeException $e) {
            $this->assertSame('Unknown table(s) in --exclude-data: nope, gone.', $e->getMessage());
        }
        $this->assertSame([], $runner->runs);
        $this->assertFileDoesNotExist("{$this->dir}/dump.sql.part");
    }

    public function testEventsOnlyWhenThereAreSome(): void
    {
        $runner = $this->runner();
        $this->export($runner);
        $this->assertNotContains('--events', $this->dumpOptions($runner));

        $runner = $this->runner();
        unlink("{$this->dir}/dump.sql");
        $this->export($runner, [], new FakeDatabase(['item'], hasEvents: true));
        $this->assertContains('--events', $this->dumpOptions($runner));
    }

    public function testWithoutIgnoreTableDataTheSessionRowsAreIncluded(): void
    {
        $runner = $this->runner("  --ignore-table=name\n  --routines\n", dumpTool: self::MYSQLDUMP);
        $this->export($runner, dumpTool: self::MYSQLDUMP);
        $options = $this->dumpOptions($runner);
        $this->assertSame([], preg_grep('/^--ignore-table/', $options));
        $this->assertStringContainsString("mysqldump can't leave out table rows: the session rows are included.", file_get_contents($this->messages));
    }

    public function testWithoutIgnoreTableDataExcludeDataIsRefused(): void
    {
        $runner = $this->runner("  --ignore-table=name\n", dumpTool: self::MYSQLDUMP);
        try {
            $this->export($runner, ['job'], dumpTool: self::MYSQLDUMP);
            $this->fail('--exclude-data must be refused.');
        } catch (RuntimeException $e) {
            $this->assertSame('--exclude-data needs mariadb-dump (mysqldump has no --ignore-table-data).', $e->getMessage());
        }
        $this->assertSame([], $runner->toolRuns());
    }

    public function testToolOutputIsWrittenUnchanged(): void
    {
        $output = "/*!50013 DEFINER=`dev`@`%` SQL SECURITY DEFINER */\nINSERT INTO `value` VALUES ('DEFINER=`a`@`b`');\n";
        $path = $this->export($this->runner(output: $output));
        $this->assertSame($output, file_get_contents($path));
    }

    public function testAFailedRunLeavesNoFile(): void
    {
        try {
            $this->export($this->runner(output: "-- half\n", exitCode: 1));
            $this->fail('A failed run must throw.');
        } catch (RuntimeException $e) {
            $this->assertSame('mariadb-dump failed (exit code 1): Access denied', $e->getMessage());
        }
        $this->assertFileDoesNotExist("{$this->dir}/dump.sql");
        $this->assertFileDoesNotExist("{$this->dir}/dump.sql.part");
    }
}
