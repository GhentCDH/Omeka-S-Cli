<?php

namespace OSC\Database;

use OSC\Cli\Reporter;
use OSC\Helper\Config\DatabaseConfig;
use RuntimeException;

/**
 * Dumps a database with one run of the dump tool (one consistent snapshot), into a DumpTarget.
 *
 * The dump never names the database, so it loads into any database (db:import). The rows of
 * 'session' are left out, and those of the tables asked for, when the tool can (--ignore-table-data);
 * the tool's output is written unchanged.
 */
final class DatabaseExporter
{
    /** Tables whose rows a backup never needs: logins that are over once the dump is restored. */
    private const ALWAYS_EXCLUDED_DATA = ['session'];

    /** Options added when the dump tool has them: no tablespace privilege needed, MySQL's tool against MariaDB, no GTID lines. */
    private const OPTIONAL_OPTIONS = [
        'no-tablespaces' => '--no-tablespaces',
        'column-statistics' => '--column-statistics=0',
        'set-gtid-purged' => '--set-gtid-purged=OFF',
    ];

    public function __construct(
        private readonly DatabaseObjects $database,
        private readonly ClientTools $tools,
        private readonly DatabaseConfig $config,
        private readonly Reporter $reporter
    ) {
    }

    /**
     * @param string[] $excludeData Tables whose rows are left out too
     *
     * @throws RuntimeException When a table is unknown, rows can't be left out, or the dump tool fails; the target is discarded
     */
    public function export(DumpTarget $target, array $excludeData): void
    {
        try {
            $options = $this->options($excludeData);
            $this->tools->dump($this->config, $options, fn (string $chunk) => $target->write($chunk));
            $target->commit();
        } catch (\Throwable $e) {
            $target->discard();
            throw $e;
        }
    }

    /**
     * @param string[] $excludeData
     *
     * @return string[]
     */
    private function options(array $excludeData): array
    {
        $tables = $this->database->tables();
        $unknown = array_values(array_diff($excludeData, $tables));
        if ($unknown !== []) {
            throw new RuntimeException('Unknown table(s) in --exclude-data: ' . implode(', ', $unknown) . '.');
        }

        $options = ['--default-character-set=utf8mb4', '--single-transaction', '--quick', '--hex-blob', '--routines', '--triggers'];
        if ($this->database->hasEvents()) {
            $options[] = '--events';
        }
        foreach (self::OPTIONAL_OPTIONS as $name => $option) {
            if ($this->tools->supportsDumpOption($name)) {
                $options[] = $option;
            }
        }

        $dumpTool = basename($this->tools->dumpTool());
        if (!$this->tools->supportsDumpOption('ignore-table-data')) {
            if ($excludeData !== []) {
                throw new RuntimeException("--exclude-data needs mariadb-dump ({$dumpTool} has no --ignore-table-data).");
            }
            $this->reporter->info("{$dumpTool} can't leave out table rows: the session rows are included.");
            return $options;
        }

        $excluded = array_intersect($tables, array_unique([...self::ALWAYS_EXCLUDED_DATA, ...$excludeData]));
        foreach ($excluded as $table) {
            $options[] = "--ignore-table-data={$this->database->name()}.{$table}";
        }
        return $options;
    }
}
