<?php

namespace OSC\Database;

use DeflateContext;
use OSC\Helper\TemporaryFile;
use RuntimeException;

/**
 * Where an export writes its dump: a file, or a stream (standard output).
 *
 * A file is written as '<path>.part-<random>', readable by its owner only from its creation (a dump holds
 * password hashes and API keys), and only renamed to its name by commit(): a failed export never leaves a
 * file that looks like a backup, and an existing file stays until the new dump is complete. The part file
 * is a TemporaryFile: a new file of a name nobody can know in advance (a symlink planted in the folder
 * can't make the export write elsewhere, and two exports to the same file don't share it), removed
 * however the run ends.
 *
 * Gzipped (a file name ending in '.gz', or asked for), the gzip stream is finished by commit() only: a
 * stream cut short by a failed export has no end, and db:import refuses it. That is how a reader of
 * standard output (a pipe into db:import) can tell a failed export, which plain SQL can't show.
 *
 * Every write is checked: a full disk or a closed pipe is an error, not a dump that looks complete.
 */
final class DumpTarget
{
    private int $bytesWritten = 0;

    /**
     * @param resource $handle The part file's, or the stream
     */
    private function __construct(
        private readonly ?string $path,
        private readonly ?TemporaryFile $part,
        private mixed $handle,
        private readonly ?DeflateContext $deflate
    ) {
    }

    /**
     * @param bool $overwrite Whether an existing file at $path may be replaced
     * @param bool $gzip      Whether to compress it (also when the name ends in '.gz')
     *
     * @throws RuntimeException When the file exists (without $overwrite), or its folder is missing or not writable
     */
    public static function toFile(string $path, bool $overwrite, bool $gzip = false): self
    {
        $folder = dirname($path);
        if (!is_dir($folder)) {
            throw new RuntimeException("The folder '{$folder}' does not exist.");
        }
        if (!is_writable($folder)) {
            throw new RuntimeException("The folder '{$folder}' is not writable.");
        }
        if (file_exists($path) && !$overwrite) {
            throw new RuntimeException("The file '{$path}' already exists. Use --force to overwrite it.");
        }

        $part = TemporaryFile::create($folder, basename($path) . '.part-');
        $gzip = $gzip || str_ends_with(strtolower($path), '.gz');
        return new self($path, $part, $part->handle(), $gzip ? deflate_init(ZLIB_ENCODING_GZIP) : null);
    }

    /**
     * @param resource $stream Standard output, usually
     * @param bool     $gzip   Whether to compress the dump
     */
    public static function toStream($stream, bool $gzip): self
    {
        return new self(null, null, $stream, $gzip ? deflate_init(ZLIB_ENCODING_GZIP) : null);
    }

    /**
     * @throws RuntimeException When the data can't be written (e.g. the disk is full, the pipe is closed)
     */
    public function write(string $data): void
    {
        $this->put($this->deflate === null ? $data : deflate_add($this->deflate, $data, ZLIB_NO_FLUSH));
        $this->bytesWritten += strlen($data);
    }

    /** Finish the dump: the gzip stream gets its end, the file its name. */
    public function commit(): void
    {
        if ($this->deflate !== null) {
            $this->put(deflate_add($this->deflate, '', ZLIB_FINISH));
        }
        if ($this->part === null) {
            if (!fflush($this->handle)) {
                throw $this->writeError();
            }
            return;
        }
        $this->part->keepAs($this->path);
    }

    /** Give up: the partial file is removed; a stream is left without its gzip end. */
    public function discard(): void
    {
        $this->part?->remove();
    }

    /** The bytes of SQL written so far (before compression). */
    public function bytesWritten(): int
    {
        return $this->bytesWritten;
    }

    /** The file's path, or null for a stream. */
    public function path(): ?string
    {
        return $this->path;
    }

    private function put(string $data): void
    {
        if ($data !== '' && @fwrite($this->handle, $data) !== strlen($data)) {
            throw $this->writeError();
        }
    }

    private function writeError(): RuntimeException
    {
        return new RuntimeException($this->part === null
            ? 'Could not write the dump to standard output.'
            : "Could not write '{$this->part->path()}'.");
    }
}
