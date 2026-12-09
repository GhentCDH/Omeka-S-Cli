<?php

namespace OSC\Database;

use PDO;
use PDOException;

/**
 * A database on a MySQL/MariaDB server, read from information_schema over PDO.
 */
final class PdoDatabase implements DatabaseObjects
{
    /** @param PDO $pdo A connection with errors as exceptions (DatabaseConfig::connect()) */
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $name
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function serverVersion(): string
    {
        return (string) $this->pdo->query('SELECT VERSION()')->fetchColumn();
    }

    public function tables(): array
    {
        // anything but a view: MariaDB also lists sequences and system-versioned tables here
        return $this->column(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE <> 'VIEW' ORDER BY TABLE_NAME"
        );
    }

    public function views(): array
    {
        return $this->column(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'VIEW' ORDER BY TABLE_NAME"
        );
    }

    public function hasTriggers(): bool
    {
        return $this->column('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? LIMIT 1') !== [];
    }

    public function hasRoutines(): bool
    {
        return $this->routines() !== [];
    }

    public function hasEvents(): bool
    {
        return $this->events() !== [];
    }

    public function dropAll(): array
    {
        $views = $this->views();
        foreach ($views as $view) {
            $this->pdo->exec('DROP VIEW IF EXISTS ' . self::quote($view));
        }

        $tables = $this->tables();
        $foreignKeyChecks = $this->pdo->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn();
        $this->pdo->exec('SET SESSION foreign_key_checks = 0');
        try {
            foreach ($tables as $table) {
                $this->pdo->exec('DROP TABLE IF EXISTS ' . self::quote($table));
            }
        } finally {
            $this->pdo->exec('SET SESSION foreign_key_checks = ' . (int) $foreignKeyChecks);
        }

        $routines = $this->routines();
        foreach ($routines as ['name' => $routine, 'type' => $type]) {
            $this->pdo->exec("DROP {$type} IF EXISTS " . self::quote($routine));
        }

        $events = $this->events();
        foreach ($events as $event) {
            $this->pdo->exec('DROP EVENT IF EXISTS ' . self::quote($event));
        }

        return ['tables' => count($tables), 'views' => count($views), 'routines' => count($routines), 'events' => count($events)];
    }

    /** @return list<array{name: string, type: 'PROCEDURE'|'FUNCTION'}> */
    private function routines(): array
    {
        $statement = $this->pdo->prepare(
            "SELECT ROUTINE_NAME AS name, ROUTINE_TYPE AS type FROM information_schema.ROUTINES
             WHERE ROUTINE_SCHEMA = ? AND ROUTINE_TYPE IN ('PROCEDURE', 'FUNCTION') ORDER BY ROUTINE_NAME"
        );
        $statement->execute([$this->name]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return string[] */
    private function events(): array
    {
        try {
            return $this->column('SELECT EVENT_NAME FROM information_schema.EVENTS WHERE EVENT_SCHEMA = ? ORDER BY EVENT_NAME');
        } catch (PDOException) {
            // a user without the EVENT privilege may not read them; it can't have made any either
            return [];
        }
    }

    /** @return string[] the first column of $sql, run with the database name as its one parameter */
    private function column(string $sql): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute([$this->name]);
        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function quote(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }
}
