<?php

namespace OSC\Database;

use RuntimeException;

/**
 * A dump to import: plain SQL or gzip (told by its first bytes), read in blocks and split into lines.
 *
 * Nothing in it is trusted to describe it: no tool comment is read, so a dump of any tool, with or
 * without comments, goes through the same checks.
 */
final class DumpFile
{
    /** The size of a read, and the longest piece of a line. */
    public const BLOCK = 1048576;

    private const GZIP_MAGIC = "\x1f\x8b";

    /** The gzip input inflated at a time (at most about 8 MiB of output, zlib's ratio is under 1:1032). */
    private const SLICE = 8192;

    /** The most of a statement a message quotes. */
    private const QUOTE_LENGTH = 60;

    /** Whether $path is a copy of standard input, removed by close(). */
    private bool $isSpooled = false;

    private function __construct(
        private readonly string $path,
        private readonly bool $isGzip,
        private readonly string $display
    ) {
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * @throws RuntimeException When the file doesn't exist or can't be read
     */
    public static function open(string $path): self
    {
        if (!is_file($path)) {
            throw new RuntimeException("The file '{$path}' does not exist.");
        }
        return new self($path, self::startsWithGzipMagic($path), $path);
    }

    /**
     * Copy a stream (standard input) to a private temporary file, so the dump can be checked in full
     * before anything is dropped, and read again for the load. close() removes the copy.
     *
     * @param resource $stream
     *
     * @throws RuntimeException When the copy can't be written
     */
    public static function spool($stream, string $tempDir): self
    {
        // tempnam() creates the file readable by its owner only
        $path = tempnam($tempDir, 'osc-dump-');
        if ($path === false) {
            throw new RuntimeException("Could not create a temporary file in '{$tempDir}'.");
        }
        $copy = fopen($path, 'wb');
        $isCopied = $copy !== false && stream_copy_to_stream($stream, $copy) !== false;
        $isCopied = $copy !== false && fclose($copy) && $isCopied;
        if (!$isCopied) {
            unlink($path);
            throw new RuntimeException("Could not copy standard input to '{$path}'.");
        }

        $dump = new self($path, self::startsWithGzipMagic($path), 'standard input');
        $dump->isSpooled = true;
        return $dump;
    }

    /** How messages name the dump: its path, or 'standard input'. */
    public function display(): string
    {
        return $this->display;
    }

    /** Done with the dump: a copy of standard input is removed. A file stays. */
    public function close(): void
    {
        if ($this->isSpooled && is_file($this->path)) {
            unlink($this->path);
        }
        $this->isSpooled = false;
    }

    /**
     * Read the whole dump and check it can be imported (D4, D5): it decompresses completely, holds a
     * CREATE TABLE, and its database statements name at most one database.
     *
     * @return string|null The one database its statements name, or null when it has none
     *
     * @throws InvalidDumpException When it can't be imported
     */
    public function verify(): ?string
    {
        $hasCreateTable = false;
        $database = null;
        foreach ($this->pieces() as $piece) {
            if (!$piece->isLineStart) {
                continue;
            }
            $hasCreateTable = $hasCreateTable || DumpLines::isCreateTable($piece->text);
            $named = DumpLines::databaseNamedBy($piece->text);
            if ($named === null) {
                continue;
            }
            if ($database !== null && $named !== $database) {
                $statement = rtrim(mb_strimwidth($piece->text, 0, self::QUOTE_LENGTH, '', 'UTF-8'));
                throw new InvalidDumpException(
                    "'{$this->display()}' holds several databases (line {$piece->line}: {$statement}). "
                    . "db:import loads one database into this instance's own: dump a single database."
                );
            }
            $database = $named;
        }

        if (!$hasCreateTable) {
            throw new InvalidDumpException("'{$this->display()}' holds no CREATE TABLE statement: it is not a database dump.");
        }
        return $database;
    }

    /**
     * The dump's lines, in pieces of at most BLOCK bytes; each call reads the file again.
     *
     * @return \Generator<LinePiece>
     *
     * @throws InvalidDumpException When a gzip dump ends before its stream does
     */
    public function pieces(): \Generator
    {
        $line = 1;
        $isLineStart = true;
        $buffer = '';
        foreach ($this->blocks() as $block) {
            $buffer .= $block;
            $offset = 0;
            $length = strlen($buffer);
            while ($offset < $length) {
                $newline = strpos($buffer, "\n", $offset);
                if ($newline !== false && $newline - $offset < self::BLOCK) {
                    yield new LinePiece($line, substr($buffer, $offset, $newline + 1 - $offset), $isLineStart);
                    $offset = $newline + 1;
                    $line++;
                    $isLineStart = true;
                } elseif ($length - $offset >= self::BLOCK) {
                    // no newline within a block: pass this much of the line on
                    yield new LinePiece($line, substr($buffer, $offset, self::BLOCK), $isLineStart);
                    $offset += self::BLOCK;
                    $isLineStart = false;
                } else {
                    break;
                }
            }
            $buffer = substr($buffer, $offset);
        }
        if ($buffer !== '') {
            yield new LinePiece($line, $buffer, $isLineStart);
        }
    }

    /**
     * The content, decompressed: plain in blocks of BLOCK bytes, gzip in the output of SLICE bytes of input.
     *
     * @return \Generator<string>
     */
    private function blocks(): \Generator
    {
        $handle = self::openHandle($this->path);
        try {
            if (!$this->isGzip) {
                while (!feof($handle)) {
                    $block = $this->readBlock($handle);
                    if ($block !== '') {
                        yield $block;
                    }
                }
                return;
            }
            yield from $this->inflated($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Every gzip member of the file, decompressed (gzip >> file, or files joined with cat, hold several),
     * SLICE bytes of input at a time: whatever the compression ratio, one call yields a few MiB at most.
     *
     * @param resource $handle
     *
     * @return \Generator<string>
     *
     * @throws InvalidDumpException When a member is cut short, or the file goes on with something that is not one
     */
    private function inflated($handle): \Generator
    {
        $input = '';
        $offset = 0;
        $inflate = null;
        $readBefore = 0;
        while (true) {
            if (strlen($input) - $offset < self::SLICE && !feof($handle)) {
                $input = substr($input, $offset) . $this->readBlock($handle);
                $offset = 0;
                continue;
            }
            if ($offset >= strlen($input)) {
                break;
            }
            if ($inflate === null) {
                // the start of a member, or what follows the last one
                if (substr($input, $offset, 2) !== self::GZIP_MAGIC) {
                    throw $this->incompleteGzip();
                }
                $inflate = inflate_init(ZLIB_ENCODING_GZIP);
                $readBefore = 0;
            }

            $output = @inflate_add($inflate, substr($input, $offset, self::SLICE), ZLIB_SYNC_FLUSH);
            if ($output === false) {
                throw $this->incompleteGzip();
            }
            // inflate_get_read_len() counts from the member's start; at a member's end, less than the slice is read
            $readNow = inflate_get_read_len($inflate);
            $read = $readNow - $readBefore;
            $readBefore = $readNow;
            $offset += $read;
            if ($output !== '') {
                yield $output;
            }

            if (inflate_get_status($inflate) === ZLIB_STREAM_END) {
                $inflate = null;
            } elseif ($read === 0) {
                throw $this->incompleteGzip();
            }
        }
        if ($inflate !== null) {
            throw $this->incompleteGzip();
        }
    }

    /**
     * @param resource $handle
     */
    private function readBlock($handle): string
    {
        $block = fread($handle, self::BLOCK);
        if ($block === false) {
            throw new RuntimeException("Could not read '{$this->display()}'.");
        }
        return $block;
    }

    private function incompleteGzip(): InvalidDumpException
    {
        return new InvalidDumpException("'{$this->display()}' is not a complete gzip file.");
    }

    private static function startsWithGzipMagic(string $path): bool
    {
        $handle = self::openHandle($path);
        $magic = fread($handle, 2);
        fclose($handle);
        return $magic === self::GZIP_MAGIC;
    }

    /** @return resource */
    private static function openHandle(string $path)
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Could not read '{$path}'.");
        }
        return $handle;
    }
}
