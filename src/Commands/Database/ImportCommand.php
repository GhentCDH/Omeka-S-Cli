<?php

namespace OSC\Commands\Database;

use OSC\Addon\InstalledAddons;
use OSC\Database\DatabaseImporter;
use OSC\Database\DumpFile;
use OSC\Database\OmekaRecords;
use OSC\Database\RestoredInstanceCheck;
use OSC\Exceptions\WarningException;
use OSC\Helper\Path;
use RuntimeException;

class ImportCommand extends AbstractDatabaseCommand
{
    private const STDIN = '-';

    public function __construct()
    {
        parent::__construct('db:import', 'Replace the Omeka S database with a SQL dump');
        $this->argument('<file>', 'Dump file (plain or gzipped), - for standard input');
        $this->option('-f --force', 'Do not ask for confirmation', 'boolval', false);
        $this->usage(
            'db:import ~/backup/omeka.sql.gz<eol/>'
            . 'db:import --force omeka.sql.gz<eol/>'
            . "ssh prd 'omeka-s-cli db:export -' | db:import - --force"
        );
    }

    public function execute(string $file, bool $force = false): void
    {
        $dump = $this->openDump($file, $force);
        try {
            $this->import($dump, $force);
        } finally {
            $dump->close();
        }
    }

    /**
     * D11: a dump on standard input is copied to a temporary file first, so it is checked in full
     * before anything is dropped; there is no terminal to confirm on, so it needs --force.
     *
     * @throws RuntimeException When the file doesn't exist, or standard input can't be used
     */
    private function openDump(string $file, bool $force): DumpFile
    {
        if ($file !== self::STDIN) {
            return DumpFile::open(Path::normalize(Path::toAbsolutePath($file, $this->getCwd())));
        }
        if (!$force) {
            throw new RuntimeException("Reading the dump from standard input needs --force: the confirmation can't be asked there.");
        }
        if (stream_isatty(STDIN)) {
            throw new RuntimeException('No dump on standard input: pipe one in, or give a file.');
        }
        return $this->info('Read standard input', work: fn () => DumpFile::spool(STDIN, sys_get_temp_dir()));
    }

    private function import(DumpFile $dump, bool $force): void
    {
        $databaseInStatements = $this->info("Check {$dump->display()}", work: fn () => $dump->verify());

        $this->confirmReplace($dump, $databaseInStatements, $force);

        $database = $this->database();
        (new DatabaseImporter($database, $this->clientTools(), $this->databaseConfig(), $this->reporter()))
            ->import($dump, $databaseInStatements);

        $check = new RestoredInstanceCheck(new InstalledAddons($this->getOmekaPath()), $this->omekaContext()->version());
        foreach ($check->findings(OmekaRecords::read($this->connection())) as $finding) {
            $this->warning($finding);
        }

        $this->success("Database '{$database->name()}' imported from '{$dump->display()}'.");
    }

    /**
     * D10: ask on a terminal, unless --force; without a terminal, --force is required.
     *
     * @throws WarningException When the answer is no
     * @throws RuntimeException When it can't ask and --force is missing
     */
    private function confirmReplace(DumpFile $dump, ?string $databaseInStatements, bool $force): void
    {
        if ($force) {
            return;
        }
        if (!stream_isatty(STDIN)) {
            throw new RuntimeException("db:import replaces the whole database: confirm with --force when it can't ask (no terminal).");
        }

        $question = sprintf(
            "This replaces all contents of database '%s' (%s) with '%s'.",
            $this->databaseConfig()->getDbname(),
            $this->getOmekaPath(),
            $dump->display()
        );
        if ($databaseInStatements !== null) {
            $question .= " Its statements for database '{$databaseInStatements}' are left out.";
        }
        if (!$this->io()->confirm("{$question} Continue?", 'n')) {
            throw new WarningException('Import cancelled.');
        }
    }
}
