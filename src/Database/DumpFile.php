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

    /** The most of a statement a message quotes. */
    private const QUOTE_LENGTH = 60;

    private function __construct(
        private readonly string $path,
        private readonly bool $isGzip
    ) {
    }

    /**
     * @throws RuntimeException When the file doesn't exist or can't be read
     */
    public static function open(string $path): self
    {
        if (!is_file($path)) {
            throw new RuntimeException("The file '{$path}' does not exist.");
        }
        $handle = self::openHandle($path);
        $magic = fread($handle, 2);
        fclose($handle);

        return new self($path, $magic === self::GZIP_MAGIC);
    }

    /** How messages name the dump. */
    public function display(): string
    {
        return $this->path;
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
     * The decompressed content, in blocks of about BLOCK bytes.
     *
     * @return \Generator<string>
     */
    private function blocks(): \Generator
    {
        $handle = self::openHandle($this->path);
        try {
            $inflate = $this->isGzip ? inflate_init(ZLIB_ENCODING_GZIP) : null;
            while (!feof($handle)) {
                $data = fread($handle, self::BLOCK);
                if ($data === false) {
                    throw new RuntimeException("Could not read '{$this->display()}'.");
                }
                if ($inflate !== null) {
                    $data = @inflate_add($inflate, $data, ZLIB_SYNC_FLUSH);
                    if ($data === false) {
                        throw $this->incompleteGzip();
                    }
                }
                if ($data !== '') {
                    yield $data;
                }
            }
            if ($inflate !== null && inflate_get_status($inflate) !== ZLIB_STREAM_END) {
                throw $this->incompleteGzip();
            }
        } finally {
            fclose($handle);
        }
    }

    private function incompleteGzip(): InvalidDumpException
    {
        return new InvalidDumpException("'{$this->display()}' is not a complete gzip file.");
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
