<?php
namespace Tests\Database;

use OSC\Database\ClientTools;
use OSC\Helper\Config\DatabaseConfig;
use OSC\Helper\Path;
use OSC\Helper\ProcessResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ClientTools::class)]
#[UsesClass(DatabaseConfig::class)]
#[UsesClass(Path::class)]
#[UsesClass(ProcessResult::class)]
class ClientToolsTest extends TestCase
{
    private const DUMP = '/usr/bin/mariadb-dump';
    private const CLIENT = '/usr/bin/mariadb';

    private function config(): DatabaseConfig
    {
        return DatabaseConfig::fromValues('omeka', 'omeka', 'secret', 'db');
    }

    private function defaultsFilePath(array $argv): string
    {
        return substr($argv[1], strlen('--defaults-file='));
    }

    public function testDumpPassesTheDefaultsFileFirstAndRemovesIt(): void
    {
        $runner = (new FakeProcessRunner())->answer(fn (array $argv) => $argv[0] === self::DUMP, "-- dump\n");
        $output = '';
        (new ClientTools(self::DUMP, self::CLIENT, $runner))
            ->dump($this->config(), ['--single-transaction'], function (string $chunk) use (&$output) {
                $output .= $chunk;
            });

        $run = $runner->runs[0];
        $this->assertSame(self::DUMP, $run['argv'][0]);
        $this->assertStringStartsWith('--defaults-file=', $run['argv'][1]);
        $this->assertSame(['--single-transaction', 'omeka'], array_slice($run['argv'], 3));
        $this->assertStringContainsString('password="secret"', $run['defaultsFile']);
        $this->assertFileDoesNotExist($this->defaultsFilePath($run['argv']));
        $this->assertSame("-- dump\n", $output);
    }

    /** --defaults-extra-file would be read before ~/.my.cnf, whose values would then win. */
    public function testTheDefaultsFileIsTheOnlyOptionFile(): void
    {
        $runner = new FakeProcessRunner();
        $tools = new ClientTools(self::DUMP, self::CLIENT, $runner);
        $tools->dump($this->config(), [], fn () => null);
        $tools->load($this->config(), []);
        foreach ($runner->toolRuns() as $argv) {
            $this->assertStringStartsWith('--defaults-file=', $argv[1]);
            $this->assertSame([], preg_grep('/^--defaults-extra-file=/', $argv));
        }
    }

    /** A row larger than the tools' default (16 MiB) must not fail the export or stop a load halfway. */
    public function testBothToolsAllowLargeRows(): void
    {
        $runner = new FakeProcessRunner();
        $tools = new ClientTools(self::DUMP, self::CLIENT, $runner);
        $tools->dump($this->config(), [], fn () => null);
        $tools->load($this->config(), []);
        $this->assertCount(2, $runner->toolRuns());
        foreach ($runner->toolRuns() as $argv) {
            $this->assertContains('--max-allowed-packet=256M', $argv);
        }
    }

    public function testAFailingToolIsAnError(): void
    {
        $runner = (new FakeProcessRunner())->answer(fn (array $argv) => $argv[0] === self::DUMP, '', 2, 'Access denied');
        try {
            (new ClientTools(self::DUMP, self::CLIENT, $runner))->dump($this->config(), [], fn () => null);
            $this->fail('A failing tool must throw.');
        } catch (RuntimeException $e) {
            $this->assertSame('mariadb-dump failed (exit code 2): Access denied', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->defaultsFilePath($runner->runs[0]['argv']));
    }

    public function testHelpIsReadOnce(): void
    {
        $runner = (new FakeProcessRunner())->answerHelp(self::DUMP, "  --ignore-table-data=name\n  --ignore-table=name\n");
        $tools = new ClientTools(self::DUMP, self::CLIENT, $runner);
        $this->assertTrue($tools->supportsDumpOption('ignore-table-data'));
        $this->assertTrue($tools->supportsDumpOption('ignore-table'));
        $this->assertCount(1, $runner->runs);
    }

    public function testAnOptionIsNotMistakenForALongerOne(): void
    {
        $runner = (new FakeProcessRunner())->answerHelp(self::DUMP, "  --ignore-table=name Do not dump the table.\n");
        $this->assertFalse((new ClientTools(self::DUMP, self::CLIENT, $runner))->supportsDumpOption('ignore-table-data'));
    }

    public function testLoadFeedsTheLinesToTheClient(): void
    {
        $runner = new FakeProcessRunner();
        (new ClientTools(self::DUMP, self::CLIENT, $runner))->load($this->config(), ["CREATE TABLE t (id int);\n", "INSERT INTO t VALUES (1);\n"]);
        $run = $runner->toolRuns()[0];
        $this->assertSame(self::CLIENT, $run[0]);
        $this->assertSame('--default-character-set=utf8mb4', $run[3]);
        $this->assertSame('omeka', $run[array_key_last($run)]);
        $this->assertSame("CREATE TABLE t (id int);\nINSERT INTO t VALUES (1);\n", $runner->runs[array_key_last($runner->runs)]['input']);
    }

    public function testTheClientRunsInSandboxModeWhenItCan(): void
    {
        $runner = (new FakeProcessRunner())->answerHelp(self::CLIENT, "  --sandbox           Disallow commands that access the file system\n");
        (new ClientTools(self::DUMP, self::CLIENT, $runner))->load($this->config(), []);
        $this->assertContains('--sandbox', $runner->toolRuns()[0]);
    }

    public function testOtherwiseWithCommandsOff(): void
    {
        $runner = (new FakeProcessRunner())->answerHelp(self::CLIENT, "  --commands          Enable or disable processing of local mysql commands.\n");
        (new ClientTools(self::DUMP, self::CLIENT, $runner))->load($this->config(), []);
        $this->assertContains('--commands=OFF', $runner->toolRuns()[0]);
    }

    public function testAnOldClientRunsWithoutASwitch(): void
    {
        $runner = (new FakeProcessRunner())->answerHelp(self::CLIENT, "  --batch  Don't use history file.\n");
        (new ClientTools(self::DUMP, self::CLIENT, $runner))->load($this->config(), []);
        $argv = $runner->toolRuns()[0];
        $this->assertSame(['--default-character-set=utf8mb4', 'omeka'], array_slice($argv, 3));
    }
}
