<?php
namespace Tests\Database;

use OSC\Database\DumpFile;
use OSC\Database\DumpLines;
use OSC\Database\InvalidDumpException;
use OSC\Database\LinePiece;
use OSC\Helper\Path;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(DumpFile::class)]
#[CoversClass(DumpLines::class)]
#[CoversClass(InvalidDumpException::class)]
#[CoversClass(LinePiece::class)]
#[UsesClass(Path::class)]
class DumpFileTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../fixtures/dumps';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/dump_file_' . uniqid();
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        Path::removeFolder($this->dir);
    }

    private function file(string $name, string $contents): string
    {
        $path = "{$this->dir}/{$name}";
        file_put_contents($path, $contents);
        return $path;
    }

    /** @return LinePiece[] */
    private function pieces(DumpFile $dump): array
    {
        return iterator_to_array($dump->pieces(), false);
    }

    public function testPlainAndGzipReadTheSame(): void
    {
        $sql = file_get_contents(self::FIXTURES . '/definers.sql');
        $plain = DumpFile::open($this->file('dump.sql', $sql));
        // the name says nothing: gzip is told by its first bytes
        $gzip = DumpFile::open($this->file('dump.bin', gzencode($sql)));
        $this->assertSame($sql, implode('', array_map(fn (LinePiece $piece) => $piece->text, $this->pieces($plain))));
        $this->assertEquals($this->pieces($plain), $this->pieces($gzip));
    }

    private function text(DumpFile $dump): string
    {
        return implode('', array_map(fn (LinePiece $piece) => $piece->text, $this->pieces($dump)));
    }

    /** gzip >> file, or files joined with cat: gzip and zcat read every member. */
    public function testEveryGzipMemberIsRead(): void
    {
        $a = "CREATE TABLE a (id int);\n";
        $b = "CREATE TABLE b (id int);\n";
        $this->assertSame($a . $b, $this->text(DumpFile::open($this->file('dump.sql.gz', gzencode($a) . gzencode($b)))));
    }

    public function testAMemberBoundaryInsideARead(): void
    {
        // a first member larger than a read, so the second starts in the middle of one
        $a = 'INSERT INTO t VALUES (\'' . bin2hex(random_bytes(1200000)) . "');\n";
        $b = "CREATE TABLE b (id int);\n";
        $this->assertGreaterThan(DumpFile::BLOCK, strlen(gzencode($a)));
        $this->assertSame($a . $b, $this->text(DumpFile::open($this->file('dump.sql.gz', gzencode($a) . gzencode($b)))));
    }

    public function testTrailingGarbageIsRefused(): void
    {
        $path = $this->file('dump.sql.gz', gzencode("CREATE TABLE a (id int);\n") . 'garbage');
        $this->expectException(InvalidDumpException::class);
        $this->expectExceptionMessage("'{$path}' is not a complete gzip file.");
        DumpFile::open($path)->verify();
    }

    public function testATruncatedSecondMemberIsRefused(): void
    {
        $second = gzencode(str_repeat("INSERT INTO t VALUES (1);\n", 1000));
        $path = $this->file('dump.sql.gz', gzencode("CREATE TABLE a (id int);\n") . substr($second, 0, 20));
        $this->expectException(InvalidDumpException::class);
        DumpFile::open($path)->verify();
    }

    /** A value that compresses very well must not be inflated in one piece. */
    public function testAHighlyCompressedLineStaysInPieces(): void
    {
        $deflate = deflate_init(ZLIB_ENCODING_GZIP);
        $gzip = deflate_add($deflate, "CREATE TABLE t (v longtext);\nINSERT INTO t VALUES ('", ZLIB_NO_FLUSH);
        for ($i = 0; $i < 64; $i++) {
            $gzip .= deflate_add($deflate, str_repeat('x', 1048576), ZLIB_NO_FLUSH);
        }
        $gzip .= deflate_add($deflate, "');\n", ZLIB_FINISH);
        $dump = DumpFile::open($this->file('dump.sql.gz', $gzip));
        unset($gzip);

        memory_reset_peak_usage();
        $base = memory_get_usage();
        $bytes = 0;
        foreach ($dump->pieces() as $piece) {
            $bytes += strlen($piece->text);
        }
        $this->assertSame(64 * 1048576 + 56, $bytes);
        $this->assertLessThan(24 * 1048576, memory_get_peak_usage() - $base);
    }

    public function testPiecesCanBeReadTwice(): void
    {
        $dump = DumpFile::open($this->file('dump.sql', "CREATE TABLE t (id int);\nINSERT INTO t VALUES (1);\n"));
        $this->assertEquals($this->pieces($dump), $this->pieces($dump));
        $this->assertCount(2, $this->pieces($dump));
    }

    public function testLinesAreNumbered(): void
    {
        $pieces = $this->pieces(DumpFile::open($this->file('dump.sql', "a\nb\nc")));
        $this->assertEquals([new LinePiece(1, "a\n", true), new LinePiece(2, "b\n", true), new LinePiece(3, 'c', true)], $pieces);
    }

    public function testAMissingFileIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("The file '{$this->dir}/none.sql' does not exist.");
        DumpFile::open("{$this->dir}/none.sql");
    }

    public function testATruncatedGzipIsRefused(): void
    {
        $gzip = gzencode(str_repeat("INSERT INTO t VALUES ('" . bin2hex(random_bytes(64)) . "');\n", 2000));
        $path = $this->file('dump.sql.gz', substr($gzip, 0, intdiv(strlen($gzip), 2)));
        $this->expectException(InvalidDumpException::class);
        $this->expectExceptionMessage("'{$path}' is not a complete gzip file.");
        DumpFile::open($path)->verify();
    }

    public function testADumpWithoutCreateTableIsRefused(): void
    {
        $path = $this->file('notes.sql', "-- just notes\nSELECT 1;\n");
        $this->expectException(InvalidDumpException::class);
        $this->expectExceptionMessage("'{$path}' holds no CREATE TABLE statement: it is not a database dump.");
        DumpFile::open($path)->verify();
    }

    public function testADumpWithoutDatabaseStatementsNamesNone(): void
    {
        $this->assertNull(DumpFile::open(self::FIXTURES . '/definers.sql')->verify());
    }

    public function testOneDatabaseIsNamed(): void
    {
        $this->assertSame('osc_fx', DumpFile::open(self::FIXTURES . '/databases.sql')->verify());
    }

    public function testSeveralDatabasesAreRefused(): void
    {
        $path = self::FIXTURES . '/all-databases.sql';
        $this->expectException(InvalidDumpException::class);
        $this->expectExceptionMessage(
            "'{$path}' holds several databases (line 175: CREATE DATABASE /*!32312 IF NOT EXISTS*/ `osc_fx2` /*!40100). "
            . "db:import loads one database into this instance's own: dump a single database."
        );
        DumpFile::open($path)->verify();
    }

    public function testEveryDatabaseStatementFormIsRead(): void
    {
        foreach ([
            '/*!40000 DROP DATABASE IF EXISTS `osc_fx`*/;',
            'CREATE DATABASE /*!32312 IF NOT EXISTS*/ `osc_fx` /*!40100 DEFAULT CHARACTER SET utf8mb4 */;',
            'create schema if not exists osc_fx;',
            'DROP SCHEMA osc_fx;',
            'USE `osc_fx`;',
            'use osc_fx',
        ] as $statement) {
            $path = $this->file('dump.sql', "{$statement}\nCREATE TABLE t (id int);\n");
            $this->assertSame('osc_fx', DumpFile::open($path)->verify(), $statement);
        }
    }

    public function testAnInsertMentioningUseIsNoDatabaseStatement(): void
    {
        $path = $this->file('dump.sql', "CREATE TABLE v (t text);\nINSERT INTO v VALUES ('a\\nUSE x;');\n(2,'USE y;\\nCREATE DATABASE z;'),\n");
        $this->assertNull(DumpFile::open($path)->verify());
    }

    public function testADumpWithoutCommentsIsAccepted(): void
    {
        $path = $this->file('dump.sql', "CREATE TABLE `t` (\n  `id` int NOT NULL\n);\nINSERT INTO `t` VALUES (1),(2);\n");
        $this->assertNull(DumpFile::open($path)->verify());
    }

    public function testALineLongerThanABlockComesInPieces(): void
    {
        $line = 'INSERT INTO t VALUES (' . str_repeat('x', (int) (3.5 * DumpFile::BLOCK)) . ");\n";
        $pieces = $this->pieces(DumpFile::open($this->file('dump.sql', "CREATE TABLE t (id int);\n{$line}USE `a`;\n")));

        $this->assertCount(6, $pieces);
        $long = array_slice($pieces, 1, 4);
        $this->assertSame([true, false, false, false], array_map(fn (LinePiece $piece) => $piece->isLineStart, $long));
        $this->assertSame([2, 2, 2, 2], array_map(fn (LinePiece $piece) => $piece->line, $long));
        $this->assertSame($line, implode('', array_map(fn (LinePiece $piece) => $piece->text, $long)));
        $this->assertEquals(new LinePiece(3, "USE `a`;\n", true), $pieces[5]);
    }

    /** @return resource */
    private function stream(string $contents)
    {
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, $contents);
        rewind($stream);
        return $stream;
    }

    public function testTheSpooledCopyIsPrivate(): void
    {
        $dump = DumpFile::spool($this->stream("CREATE TABLE t (id int);\n"), $this->dir);
        $copies = glob("{$this->dir}/osc-dump-*");
        $this->assertCount(1, $copies);
        $this->assertSame(0600, fileperms($copies[0]) & 0777);
        $this->assertSame('standard input', $dump->display());
        $this->assertNull($dump->verify());
        $dump->close();
    }

    public function testTheSpooledCopyIsRemovedOnClose(): void
    {
        $dump = DumpFile::spool($this->stream("CREATE TABLE t (id int);\n"), $this->dir);
        $dump->close();
        $this->assertSame([], glob("{$this->dir}/osc-dump-*"));

        // and when it is dropped without close()
        $dump = DumpFile::spool($this->stream("CREATE TABLE t (id int);\n"), $this->dir);
        unset($dump);
        $this->assertSame([], glob("{$this->dir}/osc-dump-*"));
    }

    public function testASpooledGzipIsDetected(): void
    {
        $sql = "CREATE TABLE t (id int);\nINSERT INTO t VALUES (1);\n";
        $dump = DumpFile::spool($this->stream(gzencode($sql)), $this->dir);
        $this->assertSame($sql, implode('', array_map(fn (LinePiece $piece) => $piece->text, $this->pieces($dump))));
        $dump->close();
    }

    public function testClosingAFileLeavesIt(): void
    {
        $path = $this->file('dump.sql', 'x');
        DumpFile::open($path)->close();
        $this->assertFileExists($path);
    }

    public function testAFileIsDisplayedByItsPath(): void
    {
        $path = $this->file('dump.sql', 'x');
        $this->assertSame($path, DumpFile::open($path)->display());
    }
}
