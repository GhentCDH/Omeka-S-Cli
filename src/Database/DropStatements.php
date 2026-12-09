<?php

namespace OSC\Database;

use InvalidArgumentException;

/**
 * The SQL that drops every object of a database: views, then tables (foreign key checks off), then
 * procedures, functions and events; a table's triggers go with it. It is the start of the client's
 * input in an import, so nothing is dropped unless the client connected, and the drops run on the
 * connection the dump is loaded on.
 */
final readonly class DropStatements
{
    private function __construct(
        public string $sql,
        public int $tables,
        public int $views,
        public int $routines,
        public int $events
    ) {
    }

    /**
     * @param string[]                                   $tables
     * @param string[]                                   $views
     * @param list<array{name: string, type: string}>   $routines type PROCEDURE or FUNCTION
     * @param string[]                                   $events
     */
    public static function fromObjects(array $tables, array $views, array $routines, array $events): self
    {
        $statements = [];
        foreach ($views as $view) {
            $statements[] = 'DROP VIEW IF EXISTS ' . self::quote($view);
        }
        foreach ($tables as $table) {
            $statements[] = 'DROP TABLE IF EXISTS ' . self::quote($table);
        }
        foreach ($routines as ['name' => $name, 'type' => $type]) {
            if (!in_array($type, ['PROCEDURE', 'FUNCTION'], true)) {
                throw new InvalidArgumentException("Unknown routine type '{$type}'.");
            }
            $statements[] = "DROP {$type} IF EXISTS " . self::quote($name);
        }
        foreach ($events as $event) {
            $statements[] = 'DROP EVENT IF EXISTS ' . self::quote($event);
        }

        $sql = '';
        if ($statements !== []) {
            $sql = "SET @osc_foreign_key_checks = @@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS = 0;\n"
                . implode(";\n", $statements) . ";\n"
                . "SET FOREIGN_KEY_CHECKS = @osc_foreign_key_checks;\n";
        }
        return new self($sql, count($tables), count($views), count($routines), count($events));
    }

    private static function quote(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }
}
