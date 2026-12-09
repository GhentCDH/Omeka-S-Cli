<?php

namespace OSC\Database;

use Ahc\Cli\Output\Writer;
use RuntimeException;

/**
 * Where an export writes its dump: a file, or standard output.
 *
 * A file is written as '<path>.part', readable by its owner only (a dump holds password hashes and API
 * keys), and only renamed to its name by commit(): a failed export never leaves a file that looks like
 * a backup, and an existing file stays until the new dump is complete. A name ending in '.gz' is
 * gzipped.
 */
final class DumpTarget
{
    private int $bytesWritten = 0;

    /**
     * @param resource|null $handle
     */
    private function __construct(
        private readonly ?string $path,
        private mixed $handle,
        private readonly ?Writer $writer
    ) {
    }

    /**
     * @param bool $overwrite Whether an existing file at $path may be replaced
     *
     * @throws RuntimeException When the file exists (without $overwrite), or its folder is missing or not writable
     */
    public static function toFile(string $path, bool $overwrite): self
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

        $part = "{$path}.part";
        $wrapper = str_ends_with(strtolower($path), '.gz') ? 'compress.zlib://' : '';
        $handle = @fopen($wrapper . $part, 'wb');
        if ($handle === false) {
            throw new RuntimeException("Could not write '{$part}'.");
        }
        // before the first byte: the dump holds secrets
        chmod($part, 0600);

        return new self($path, $handle, null);
    }

    /** Plain SQL on standard output, through the command's data writer. */
    public static function toStdout(Writer $writer): self
    {
        return new self(null, null, $writer);
    }

    /**
     * @throws RuntimeException When the data can't be written (e.g. the disk is full)
     */
    public function write(string $data): void
    {
        if ($this->writer !== null) {
            $this->writer->raw($data);
        } elseif (fwrite($this->handle, $data) !== strlen($data)) {
            throw new RuntimeException("Could not write '{$this->path}.part'.");
        }
        $this->bytesWritten += strlen($data);
    }

    /** Finish the dump: the file gets its name. */
    public function commit(): void
    {
        if ($this->path === null) {
            return;
        }
        $this->close();
        if (!rename("{$this->path}.part", $this->path)) {
            throw new RuntimeException("Could not rename '{$this->path}.part' to '{$this->path}'.");
        }
    }

    /** Give up: the partial file is removed. */
    public function discard(): void
    {
        if ($this->path === null) {
            return;
        }
        $this->close();
        if (is_file("{$this->path}.part")) {
            unlink("{$this->path}.part");
        }
    }

    /** The bytes of SQL written so far (before compression). */
    public function bytesWritten(): int
    {
        return $this->bytesWritten;
    }

    /** The file's path, or null for standard output. */
    public function path(): ?string
    {
        return $this->path;
    }

    private function close(): void
    {
        if ($this->handle !== null) {
            $isClosed = fclose($this->handle);
            $this->handle = null;
            if (!$isClosed) {
                throw new RuntimeException("Could not write '{$this->path}.part'.");
            }
        }
    }
}
