<?php

namespace OSC\Commands\Database;

use OSC\Database\DatabaseExporter;
use OSC\Database\DumpTarget;
use OSC\Helper\ByteSize;
use OSC\Helper\Path;
use RuntimeException;

class ExportCommand extends AbstractDatabaseCommand
{
    private const STDOUT = '-';

    public function __construct()
    {
        parent::__construct('db:export', 'Export the Omeka S database to a SQL file');
        $this->argument('<file>', 'Dump file, - for standard output; a name ending in .gz is compressed');
        $this->option('--exclude-data', 'Comma-separated tables whose rows are left out, besides session');
        $this->option('-f --force', 'Overwrite an existing file, and allow a file inside the Omeka S folder', 'boolval', false);
        $this->option('-z --gzip', 'Compress the dump (also for a name ending in .gz); on standard output, a failed export then shows as an incomplete gzip', 'boolval', false);
        $this->usage(
            'db:export ~/backup/omeka.sql.gz<eol/>'
            . "db:export --gzip - | ssh backup 'cat > omeka.sql.gz'<eol/>"
            . 'db:export --exclude-data log,job omeka.sql.gz'
        );
    }

    public function execute(string $file, ?string $excludeData = null, bool $force = false, bool $gzip = false): void
    {
        $tables = $excludeData === null ? [] : array_values(array_filter(array_map('trim', explode(',', $excludeData)), 'strlen'));

        $path = null;
        if ($file !== self::STDOUT) {
            $path = Path::normalize(Path::toAbsolutePath($file, $this->getCwd()));
            $this->checkOutsideOmeka($path, $force);
        }

        $database = $this->database();
        $exporter = new DatabaseExporter($database, $this->clientTools(), $this->databaseConfig(), $this->reporter());
        // the dump goes to STDOUT itself, not through the data writer: every write must be checked
        $target = $path === null ? DumpTarget::toStream(STDOUT, $gzip) : DumpTarget::toFile($path, $force, $gzip);
        $this->info("Export database {$database->name()}", work: fn () => $exporter->export($target, $tables));

        if ($path !== null) {
            $this->success(sprintf("Database '%s' exported to '%s' (%s).", $database->name(), $path, ByteSize::format((int) filesize($path))));
        }
    }

    /**
     * A dump holds password hashes and API keys: inside the Omeka S folder, the web server may serve it.
     *
     * @throws RuntimeException When $path is inside the Omeka S folder, without --force
     */
    private function checkOutsideOmeka(string $path, bool $force): void
    {
        $folder = realpath(dirname($path));
        $omekaPath = realpath($this->getOmekaPath());
        if ($folder === false || $omekaPath === false || !Path::isInside($folder, $omekaPath)) {
            return;
        }
        if (!$force) {
            throw new RuntimeException(
                "Refusing to write the dump inside the Omeka S folder ({$omekaPath}): it holds password hashes and API keys, "
                . 'and may be served over the web. Write it elsewhere, or use --force.'
            );
        }
        $this->warning('The dump is written inside the Omeka S folder; make sure the web server does not serve it.');
    }
}
