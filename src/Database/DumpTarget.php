<?php

namespace OSC\Database;

use DeflateContext;
use RuntimeException;

/**
 * Where an export writes its dump: a file, or a stream (standard output).
 *
 * A file is written as '<path>.part-<random>', readable by its owner only from its creation (a dump holds
 * password hashes and API keys), and only renamed to its name by commit(): a failed export never leaves a
 * file that looks like a backup, and an existing file stays until the new dump is complete. The part file
 * is a new file of a name nobody can know in advance, so a symlink planted in the folder can't make the
 * export write elsewhere, and two exports to the same file don't share it.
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
     * @param resource|null $handle
     */
    private function __construct(
        private readonly ?string $path,
        private readonly ?string $partPath,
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

        $part = "{$path}.part-" . bin2hex(random_bytes(4));
        // 'x': a new file only, never an existing file or symlink; the umask makes it private from its creation
        $umask = umask(0077);
        try {
            $handle = @fopen($part, 'xb');
        } finally {
            umask($umask);
        }
        if ($handle === false) {
            throw new RuntimeException("Could not create '{$part}'.");
        }

        $gzip = $gzip || str_ends_with(strtolower($path), '.gz');
        return new self($path, $part, $handle, $gzip ? deflate_init(ZLIB_ENCODING_GZIP) : null);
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
        if ($this->path === null) {
            if (!fflush($this->handle)) {
                throw $this->writeError();
            }
            return;
        }
        $this->close();
        if (!rename($this->partPath, $this->path)) {
            throw new RuntimeException("Could not rename '{$this->partPath}' to '{$this->path}'.");
        }
    }

    /** Give up: the partial file is removed; a stream is left without its gzip end. */
    public function discard(): void
    {
        if ($this->path === null) {
            return;
        }
        $this->close();
        if (is_file($this->partPath)) {
            unlink($this->partPath);
        }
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

    private function close(): void
    {
        if ($this->handle !== null) {
            $isClosed = fclose($this->handle);
            $this->handle = null;
            if (!$isClosed) {
                throw $this->writeError();
            }
        }
    }

    private function writeError(): RuntimeException
    {
        return new RuntimeException($this->path === null
            ? 'Could not write the dump to standard output.'
            : "Could not write '{$this->partPath}'.");
    }
}
