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
    public function __construct()
    {
        parent::__construct('db:import', 'Replace the Omeka S database with a SQL dump');
        $this->argument('<file>', 'Dump file (plain or gzipped)');
        $this->option('-f --force', 'Do not ask for confirmation', 'boolval', false);
        $this->usage(
            'db:import ~/backup/omeka.sql.gz<eol/>'
            . 'db:import --force omeka.sql.gz'
        );
    }

    public function execute(string $file, bool $force = false): void
    {
        $dump = DumpFile::open(Path::normalize(Path::toAbsolutePath($file, $this->getCwd())));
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
