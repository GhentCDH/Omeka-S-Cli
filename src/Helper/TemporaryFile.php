<?php

namespace OSC\Helper;

use RuntimeException;

/**
 * A new file, readable by its owner only from its creation, under a random name nobody can plant a
 * symlink at in advance. It is removed by remove(), and else when the run ends, however it ends: a
 * normal exit, an uncaught exception, a fatal error, or a signal that OSC\Cli\Interrupts turns into an
 * exit (only SIGKILL and a power cut leave it). keepAs() makes it a file that stays.
 *
 * For files that may hold secrets: database credentials, a dump.
 */
final class TemporaryFile
{
    /** @var resource|null */
    private $handle;
    private bool $isRemovable = true;

    /**
     * @param resource $handle
     */
    private function __construct(private string $path, $handle)
    {
        $this->handle = $handle;
        // shutdown functions run on exit(), uncaught exceptions and fatal errors, unlike finally blocks
        register_shutdown_function(fn () => $this->remove());
    }

    /**
     * @param string $prefix The start of its name, followed by random characters
     *
     * @throws RuntimeException When the folder is missing or not writable
     */
    public static function create(string $folder, string $prefix): self
    {
        $path = rtrim($folder, '/') . '/' . $prefix . bin2hex(random_bytes(8));
        // 'x': a new file only, never an existing file or symlink; the umask makes it private from its creation
        $umask = umask(0077);
        try {
            $handle = @fopen($path, 'xb');
        } finally {
            umask($umask);
        }
        if ($handle === false) {
            throw new RuntimeException("Could not create a temporary file in '{$folder}'.");
        }
        return new self($path, $handle);
    }

    public function path(): string
    {
        return $this->path;
    }

    /** @return resource The file, open for writing */
    public function handle()
    {
        if ($this->handle === null) {
            throw new RuntimeException("The temporary file '{$this->path}' is closed.");
        }
        return $this->handle;
    }

    /**
     * Close it, so its content is on disk for another process to read.
     *
     * @throws RuntimeException When the data can't be written
     */
    public function close(): void
    {
        if ($this->handle !== null) {
            $isClosed = fclose($this->handle);
            $this->handle = null;
            if (!$isClosed) {
                throw new RuntimeException("Could not write '{$this->path}'.");
            }
        }
    }

    /**
     * Close it and give it its name: it is no longer temporary.
     *
     * @throws RuntimeException When it can't be written or renamed
     */
    public function keepAs(string $path): void
    {
        $this->close();
        if (!rename($this->path, $path)) {
            throw new RuntimeException("Could not rename '{$this->path}' to '{$path}'.");
        }
        $this->isRemovable = false;
        $this->path = $path;
    }

    /** Close and delete it, unless kept; again is a no-op. */
    public function remove(): void
    {
        if ($this->handle !== null) {
            @fclose($this->handle);
            $this->handle = null;
        }
        if ($this->isRemovable) {
            $this->isRemovable = false;
            if (is_file($this->path) || is_link($this->path)) {
                @unlink($this->path);
            }
        }
    }
}
