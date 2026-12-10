<?php

namespace OSC\Database;

use OSC\Helper\Config\DatabaseConfig;
use OSC\Helper\ProcessRunner;
use RuntimeException;

/**
 * A dump tool and a client of one pair (mariadb-dump and mariadb, or mysqldump and mysql), run with the
 * credentials of a database.
 *
 * The credentials go to the tools in a temporary defaults file, never on the command line, where the
 * process list would show the password. It is the only option file they read (--defaults-file), so
 * database.ini decides where they connect, not the user's ~/.my.cnf. What a tool supports is read from its --help, not guessed from
 * its name: on Debian, 'mysql' may be MariaDB's client.
 */
final class ClientTools
{
    /**
     * The largest statement or row the tools send or receive (their default is 16 MiB): a dump's
     * multi-row INSERTs stay near 1 MiB, but one large value (HTML, a job log) makes a larger row. The
     * server's own max_allowed_packet still applies.
     */
    private const MAX_ALLOWED_PACKET = '256M';

    /** @var array<string, string> the --help text of each tool, read once */
    private array $help = [];

    public function __construct(
        private readonly string $dumpTool,
        private readonly string $client,
        private readonly ProcessRunner $runner
    ) {
    }

    public function dumpTool(): string
    {
        return $this->dumpTool;
    }

    public function client(): string
    {
        return $this->client;
    }

    /**
     * Dump $config's database; the dump goes to $onOutput as it is written.
     *
     * @param string[]              $options  The dump tool's options
     * @param \Closure(string):void $onOutput
     *
     * @throws RuntimeException When the dump tool fails
     */
    public function dump(DatabaseConfig $config, array $options, \Closure $onOutput): void
    {
        $this->runWithCredentials($config, $this->dumpTool, [...$options, $config->getDbname()], $onOutput);
    }

    /**
     * Run the SQL of $lines in $config's database, with the client's local commands (shell, files) off
     * when the client can turn them off.
     *
     * @param iterable<string> $lines
     *
     * @throws RuntimeException When the client fails
     */
    public function load(DatabaseConfig $config, iterable $lines): void
    {
        $arguments = ['--default-character-set=utf8mb4'];
        $switch = $this->localCommandsSwitch();
        if ($switch !== null) {
            $arguments[] = $switch;
        }
        $arguments[] = $config->getDbname();

        $this->runWithCredentials($config, $this->client, $arguments, null, $lines);
    }

    public function supportsDumpOption(string $option): bool
    {
        return $this->supports($this->dumpTool, $option);
    }

    public function supportsClientOption(string $option): bool
    {
        return $this->supports($this->client, $option);
    }

    /** MariaDB's client: --sandbox; MySQL's: --commands=OFF; both still process DELIMITER. */
    private function localCommandsSwitch(): ?string
    {
        if ($this->supportsClientOption('sandbox')) {
            return '--sandbox';
        }
        if ($this->supportsClientOption('commands')) {
            return '--commands=OFF';
        }
        return null;
    }

    private function supports(string $tool, string $option): bool
    {
        if (!isset($this->help[$tool])) {
            $help = '';
            $this->runner->run([$tool, '--help'], function (string $chunk) use (&$help) {
                $help .= $chunk;
            });
            $this->help[$tool] = $help;
        }

        // '--ignore-table' must not match '--ignore-table-data'
        return preg_match('/(?<![\w-])--' . preg_quote($option, '/') . '(?![\w-])/', $this->help[$tool]) === 1;
    }

    /**
     * @param string[]                   $arguments
     * @param \Closure(string):void|null $onOutput
     * @param iterable<string>|null      $input
     */
    private function runWithCredentials(DatabaseConfig $config, string $tool, array $arguments, ?\Closure $onOutput, ?iterable $input = null): void
    {
        $defaultsFile = $config->writeDefaultsFile();
        try {
            // the only option file read, and the first argument: with --defaults-extra-file the client would
            // read ~/.my.cnf after it, and a host or user there would win over database.ini
            $result = $this->runner->run(
                [$tool, "--defaults-file={$defaultsFile->path()}", '--max-allowed-packet=' . self::MAX_ALLOWED_PACKET, ...$arguments],
                $onOutput,
                $input
            );
        } finally {
            $defaultsFile->remove();
        }

        if (!$result->isSuccessful()) {
            $reason = $result->stderr === '' ? '.' : ": {$result->stderr}";
            throw new RuntimeException(sprintf('%s failed (exit code %d)%s', basename($tool), $result->exitCode, $reason));
        }
    }
}
