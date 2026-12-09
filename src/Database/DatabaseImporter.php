<?php

namespace OSC\Database;

use OSC\Cli\Reporter;
use OSC\Helper\Config\DatabaseConfig;

/**
 * Replaces a database's contents with a dump: everything in it is dropped (so no table of a module
 * installed after the dump survives), then the dump is loaded through the client, made compatible
 * line by line (DumpCompatibility). The dump must have been checked first (DumpFile::verify()).
 */
final class DatabaseImporter
{
    public function __construct(
        private readonly DatabaseObjects $database,
        private readonly ClientTools $tools,
        private readonly DatabaseConfig $config,
        private readonly Reporter $reporter
    ) {
    }

    /**
     * @param string|null $databaseInStatements The database the dump's statements name (DumpFile::verify())
     *
     * @throws \RuntimeException When a drop or the client fails
     */
    public function import(DumpFile $dump, ?string $databaseInStatements): void
    {
        $dropped = $this->database->dropAll();
        $this->reporter->info(sprintf(
            "Emptied database '%s': %d table(s), %d view(s), %d routine(s), %d event(s) dropped.",
            $this->database->name(),
            $dropped['tables'],
            $dropped['views'],
            $dropped['routines'],
            $dropped['events']
        ));

        $blocks = (new DumpCompatibility($databaseInStatements))->blocks($dump->pieces());
        $this->reporter->info("Load {$dump->display()}", work: fn () => $this->tools->load($this->config, $blocks));
    }
}
