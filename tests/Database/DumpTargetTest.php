<?php
namespace Tests\Database;

use OSC\Database\DumpTarget;
use OSC\Helper\Path;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(DumpTarget::class)]
#[UsesClass(Path::class)]
class DumpTargetTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/dump_target_' . uniqid();
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        Path::removeFolder($this->dir);
    }

    public function testTheFileIsPrivate(): void
    {
        $path = "{$this->dir}/dump.sql";
        $umask = umask(0);
        try {
            $target = DumpTarget::toFile($path, false);
        } finally {
            umask($umask);
        }
        $this->assertSame(0600, fileperms($this->partFile($path)) & 0777);
        $target->write("CREATE TABLE t (id int);\n");
        $target->commit();
        $this->assertSame(0600, fileperms($path) & 0777);
        $this->assertSame([], $this->partFiles($path));
        $this->assertSame("CREATE TABLE t (id int);\n", file_get_contents($path));
        $this->assertSame($path, $target->path());
        $this->assertSame(25, $target->bytesWritten());
    }

    public function testAGzNameIsCompressed(): void
    {
        $path = "{$this->dir}/dump.SQL.GZ";
        $target = DumpTarget::toFile($path, false);
        $target->write("CREATE TABLE t (id int);\n");
        $target->write("INSERT INTO t VALUES (1);\n");
        $target->commit();
        $this->assertSame("\x1f\x8b", substr(file_get_contents($path), 0, 2));
        $this->assertSame("CREATE TABLE t (id int);\nINSERT INTO t VALUES (1);\n", gzdecode(file_get_contents($path)));
    }

    public function testAnExistingFileIsRefused(): void
    {
        $path = "{$this->dir}/dump.sql";
        file_put_contents($path, 'old');
        try {
            DumpTarget::toFile($path, false);
            $this->fail('An existing file must be refused.');
        } catch (RuntimeException $e) {
            $this->assertSame("The file '{$path}' already exists. Use --force to overwrite it.", $e->getMessage());
        }
        $this->assertSame('old', file_get_contents($path));
    }

    public function testAnExistingFileIsOverwrittenWithOverwrite(): void
    {
        $path = "{$this->dir}/dump.sql";
        file_put_contents($path, 'old');
        $target = DumpTarget::toFile($path, true);
        $this->assertSame('old', file_get_contents($path), 'The old file stays until the dump is complete.');
        $target->write('new');
        $target->commit();
        $this->assertSame('new', file_get_contents($path));
    }

    public function testDiscardLeavesNothing(): void
    {
        $path = "{$this->dir}/dump.sql";
        $target = DumpTarget::toFile($path, false);
        $target->write('half');
        $target->discard();
        $this->assertFileDoesNotExist($path);
        $this->assertSame([], $this->partFiles($path));
    }

    /** @return string[] the part files of $path */
    private function partFiles(string $path): array
    {
        return glob("{$path}.part*");
    }

    private function partFile(string $path): string
    {
        $files = $this->partFiles($path);
        $this->assertCount(1, $files);
        return $files[0];
    }

    /** Another user who can write to the folder can't make the export write elsewhere. */
    public function testAPlantedPartSymlinkIsNotFollowed(): void
    {
        $path = "{$this->dir}/dump.sql";
        $victim = "{$this->dir}/victim";
        file_put_contents($victim, 'keep');
        symlink($victim, "{$path}.part");

        $target = DumpTarget::toFile($path, false);
        $target->write("CREATE TABLE t (id int);\n");
        $target->commit();

        $this->assertSame('keep', file_get_contents($victim));
        $this->assertFalse(is_link($path));
        $this->assertSame("CREATE TABLE t (id int);\n", file_get_contents($path));
    }

    public function testTwoExportsToOneFileDontShareAPartFile(): void
    {
        $path = "{$this->dir}/dump.sql";
        $first = DumpTarget::toFile($path, true);
        $second = DumpTarget::toFile($path, true);
        $first->write("first\n");
        $second->write("second\n");
        $first->commit();
        $second->commit();
        $this->assertSame("second\n", file_get_contents($path));
    }

    public function testAMissingFolderIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("The folder '{$this->dir}/missing' does not exist.");
        DumpTarget::toFile("{$this->dir}/missing/dump.sql", false);
    }

    /** @return resource */
    private function memory()
    {
        return fopen('php://memory', 'w+b');
    }

    /** @param resource $stream */
    private function contents($stream): string
    {
        rewind($stream);
        return stream_get_contents($stream);
    }

    public function testAStreamGetsThePlainSql(): void
    {
        $stream = $this->memory();
        $target = DumpTarget::toStream($stream, false);
        $target->write("CREATE TABLE t (id int);\n");
        $target->commit();
        $this->assertSame("CREATE TABLE t (id int);\n", $this->contents($stream));
        $this->assertNull($target->path());
    }

    public function testAFailedStreamWriteIsAnError(): void
    {
        $file = "{$this->dir}/read-only";
        touch($file);
        $target = DumpTarget::toStream(fopen($file, 'rb'), false);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not write the dump to standard output.');
        $target->write("CREATE TABLE t (id int);\n");
    }

    /** Without its end, a gzip stream is refused by db:import: a failed export can't pass for a complete one. */
    public function testGzipOnAStreamIsFinishedOnCommitOnly(): void
    {
        $sql = str_repeat("INSERT INTO t VALUES (1);\n", 1000);

        $failed = $this->memory();
        $target = DumpTarget::toStream($failed, true);
        $target->write($sql);
        $target->discard();
        $inflate = inflate_init(ZLIB_ENCODING_GZIP);
        inflate_add($inflate, $this->contents($failed), ZLIB_SYNC_FLUSH);
        $this->assertNotSame(ZLIB_STREAM_END, inflate_get_status($inflate));

        $complete = $this->memory();
        $target = DumpTarget::toStream($complete, true);
        $target->write($sql);
        $target->commit();
        $this->assertSame($sql, gzdecode($this->contents($complete)));
    }

    public function testGzipCompressesAFileOfAnyName(): void
    {
        $path = "{$this->dir}/dump.sql";
        $target = DumpTarget::toFile($path, false, true);
        $target->write("CREATE TABLE t (id int);\n");
        $target->commit();
        $this->assertSame("CREATE TABLE t (id int);\n", gzdecode(file_get_contents($path)));
    }
}
