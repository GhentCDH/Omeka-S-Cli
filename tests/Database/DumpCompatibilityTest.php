<?php
namespace Tests\Database;

use OSC\Database\DumpCompatibility;
use OSC\Database\DumpFile;
use OSC\Database\DumpLines;
use OSC\Database\LinePiece;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DumpCompatibility::class)]
#[CoversClass(DumpLines::class)]
#[UsesClass(DumpFile::class)]
#[UsesClass(LinePiece::class)]
class DumpCompatibilityTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../fixtures/dumps';

    private function compatible(string $fixture, ?string $dumpDatabase = null): string
    {
        $dump = DumpFile::open(self::FIXTURES . "/{$fixture}");
        return implode('', iterator_to_array((new DumpCompatibility($dumpDatabase))->blocks($dump->pieces()), false));
    }

    /** @param string[] $lines */
    private function compatibleLines(array $lines, ?string $dumpDatabase = null): string
    {
        $pieces = [];
        foreach ($lines as $i => $line) {
            $pieces[] = new LinePiece($i + 1, $line, true);
        }
        return implode('', iterator_to_array((new DumpCompatibility($dumpDatabase))->blocks($pieces), false));
    }

    public function testTheOneDatabasesStatementsAreLeftOut(): void
    {
        $original = file(self::FIXTURES . '/databases.sql');
        $leftOut = fn (string $line) => preg_match('/^(\/\*!40000 DROP DATABASE|CREATE DATABASE|USE )/', $line) === 1;
        $this->assertCount(4, array_filter($original, $leftOut));
        // every other line as it was, but for its DEFINER; a line left out stays as an empty line
        $this->assertSame(
            implode('', array_map(fn (string $line) => $leftOut($line) ? "\n" : DumpLines::withCurrentUserAsDefiner($line), $original)),
            $this->compatible('databases.sql', 'osc_fx')
        );
    }

    public function testEveryDefinerFormIsRewritten(): void
    {
        $output = $this->compatible('definers.sql');
        preg_match_all('/DEFINER=\S+/', $output, $definers);
        $this->assertCount(5, $definers[0]);
        foreach ($definers[0] as $definer) {
            $this->assertStringStartsWith('DEFINER=CURRENT_USER', $definer);
        }
        $this->assertStringContainsString('/*!50013 DEFINER=CURRENT_USER SQL SECURITY DEFINER */', $output);
        $this->assertStringContainsString("/*!50003 CREATE*/ /*!50017 DEFINER=CURRENT_USER*/ /*!50003 TRIGGER", $output);
    }

    public function testABareDefinerIsRewritten(): void
    {
        $this->assertSame(
            "CREATE DEFINER=CURRENT_USER PROCEDURE p() SELECT 1;\n",
            $this->compatibleLines(["CREATE DEFINER=root@localhost PROCEDURE p() SELECT 1;\n"])
        );
    }

    public function testRowsAreNeverChanged(): void
    {
        $rows = [
            "INSERT INTO `value` VALUES ('DEFINER=`a`@`b`'),('x');\n",
            "INSERT INTO `value` VALUES\n",
            // mariadb-dump writes each row on a line of its own
            "(1,'DEFINER=`a`@`b`'),\n",
            "(2,'USE `osc_fx`;'),\n",
            "(3,'SET @@SESSION.SQL_LOG_BIN= 0;');\n",
        ];
        $this->assertSame(implode('', $rows), $this->compatibleLines($rows, 'osc_fx'));
    }

    public function testGtidAndLogBinLinesAreLeftOut(): void
    {
        $output = $this->compatible('gtid.sql');
        $this->assertStringNotContainsString('GTID_PURGED', $output);
        $this->assertStringNotContainsString('4e11fa47-71ca-11e1-9e33-c80aa9429562', $output);
        $this->assertStringNotContainsString('@@SESSION.SQL_LOG_BIN=', $output);
        $this->assertStringNotContainsString('SET @@SESSION.SQL_LOG_BIN = @MYSQLDUMP_TEMP_LOG_BIN;', $output);
        $this->assertStringContainsString("\n-- Table structure for table `osc_log`\n", $output);
        $this->assertSame(194, substr_count($output, "\n"), 'Every line is still there: the client\'s "at line N" matches the file.');
    }

    public function testTheSandboxLineIsKept(): void
    {
        $this->assertStringStartsWith("/*M!999999\\- enable the sandbox mode */ \n", $this->compatible('definers.sql'));
    }

    public function testAContinuationPieceIsNeverChanged(): void
    {
        $pieces = [
            new LinePiece(1, "INSERT INTO t VALUES ('", true),
            new LinePiece(1, "USE osc_fx; DEFINER=`a`@`b` x');\n", false),
        ];
        $output = implode('', iterator_to_array((new DumpCompatibility('osc_fx'))->blocks($pieces), false));
        $this->assertSame("INSERT INTO t VALUES ('USE osc_fx; DEFINER=`a`@`b` x');\n", $output);
    }

    public function testTheRestOfALeftOutLineIsLeftOutToo(): void
    {
        $pieces = [
            new LinePiece(1, 'SET @@GLOBAL.GTID_PURGED=/*!80000 \'+\'*/ \'' . str_repeat('a', 10), true),
            new LinePiece(1, "bbb';\n", false),
            new LinePiece(2, "CREATE TABLE t (id int);\n", true),
        ];
        $output = implode('', iterator_to_array((new DumpCompatibility(null))->blocks($pieces), false));
        $this->assertSame("\nCREATE TABLE t (id int);\n", $output);
    }

    /** mysqldump/mariadb-dump switch the database's collation around a routine created under another one. */
    public function testAlterDatabaseLinesAreLeftOut(): void
    {
        $lines = [
            "ALTER DATABASE `omeka` CHARACTER SET latin1 COLLATE latin1_swedish_ci ;\n",
            "CREATE DEFINER=`root`@`%` PROCEDURE `p`() SELECT 1 ;;\n",
            "/*!40101 ALTER SCHEMA `omeka` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci */ ;\n",
        ];
        $this->assertSame("\nCREATE DEFINER=CURRENT_USER PROCEDURE `p`() SELECT 1 ;;\n\n", $this->compatibleLines($lines));
    }

    public function testBlocksAreAboutOneMebibyte(): void
    {
        $line = str_repeat('x', 99) . "\n";
        $count = intdiv(10 * DumpFile::BLOCK, 100);
        $pieces = (function () use ($line, $count) {
            for ($i = 1; $i <= $count; $i++) {
                yield new LinePiece($i, $line, true);
            }
        })();
        $blocks = iterator_to_array((new DumpCompatibility(null))->blocks($pieces), false);
        $last = array_pop($blocks);
        $this->assertNotEmpty($blocks);
        foreach ($blocks as $block) {
            $this->assertGreaterThanOrEqual(DumpFile::BLOCK, strlen($block));
            $this->assertLessThan(DumpFile::BLOCK + 100, strlen($block));
        }
        $this->assertSame($count * 100, array_sum(array_map('strlen', $blocks)) + strlen($last));
    }
}
