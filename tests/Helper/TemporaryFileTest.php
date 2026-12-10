<?php
namespace Tests\Helper;

use OSC\Cli\Interrupts;
use OSC\Helper\TemporaryFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(TemporaryFile::class)]
#[CoversClass(Interrupts::class)]
class TemporaryFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/osc-temporary-file-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob("{$this->dir}/*") as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testItIsPrivateFromItsCreationAndOfARandomName(): void
    {
        $umask = umask(0);
        try {
            $first = TemporaryFile::create($this->dir, 'osc-test-');
            $second = TemporaryFile::create($this->dir, 'osc-test-');
        } finally {
            umask($umask);
        }
        $this->assertNotSame($first->path(), $second->path());
        $this->assertStringStartsWith("{$this->dir}/osc-test-", $first->path());
        $this->assertSame(0600, fileperms($first->path()) & 0777);
        $first->remove();
        $second->remove();
    }

    public function testRemoveDeletesItAndMayBeRepeated(): void
    {
        $file = TemporaryFile::create($this->dir, 'osc-test-');
        fwrite($file->handle(), 'secret');
        $file->remove();
        $file->remove();
        $this->assertFileDoesNotExist($file->path());
    }

    public function testKeepAsGivesItItsName(): void
    {
        $file = TemporaryFile::create($this->dir, 'osc-test-');
        fwrite($file->handle(), 'dump');
        $file->keepAs("{$this->dir}/dump.sql");
        $file->remove();
        $this->assertSame('dump', file_get_contents("{$this->dir}/dump.sql"));
        $this->assertSame(["{$this->dir}/dump.sql"], glob("{$this->dir}/*"));
    }

    public function testAMissingFolderIsAnError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Could not create a temporary file in '{$this->dir}/missing'.");
        TemporaryFile::create("{$this->dir}/missing", 'osc-test-');
    }

    /** @return array<string, array{string, int}> how the run ends, and its exit code */
    public static function endings(): array
    {
        return [
            'a normal exit' => ['exit', 0],
            'an uncaught exception' => ['exception', 255],
            'a fatal error' => ['fatal', 255],
            'Ctrl-C' => ['interrupt', 128 + SIGINT],
            'kill' => ['terminate', 128 + SIGTERM],
            'a closed terminal' => ['hangup', 128 + SIGHUP],
        ];
    }

    /** However the run ends (but SIGKILL), no temporary file stays: one may hold a password. */
    #[DataProvider('endings')]
    public function testNoFileStaysWhenTheRunEnds(string $ending, int $exitCode): void
    {
        exec(
            implode(' ', array_map('escapeshellarg', [PHP_BINARY, __DIR__ . '/scripts/temporary-file.php', $ending, $this->dir])) . ' 2>/dev/null',
            $output,
            $code
        );
        $this->assertSame($exitCode, $code);
        $this->assertStringStartsWith("{$this->dir}/osc-test-", $output[0] ?? '');
        $this->assertNotContains('still running', $output);
        $this->assertSame([], glob("{$this->dir}/*"));
    }

    public function testAFileKeptStaysWhenTheRunEnds(): void
    {
        exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, __DIR__ . '/scripts/temporary-file.php', 'keep', $this->dir])) . ' 2>/dev/null', $output, $code);
        $this->assertSame(0, $code);
        $this->assertSame(["{$this->dir}/kept"], glob("{$this->dir}/*"));
    }
}
