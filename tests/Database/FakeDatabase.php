<?php
namespace Tests\Database;

use OSC\Database\DatabaseObjects;
use OSC\Database\DropStatements;

/**
 * A database with fixed objects.
 */
final class FakeDatabase implements DatabaseObjects
{
    /**
     * @param string[] $tables
     * @param string[] $views
     */
    public function __construct(
        private array $tables = ['item', 'resource', 'session'],
        private array $views = [],
        private readonly bool $hasTriggers = false,
        private readonly bool $hasRoutines = false,
        private readonly bool $hasEvents = false,
        private readonly string $name = 'omeka',
        private readonly string $serverVersion = '11.4.5-MariaDB'
    ) {
        sort($this->tables);
        sort($this->views);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function serverVersion(): string
    {
        return $this->serverVersion;
    }

    public function tables(): array
    {
        return $this->tables;
    }

    public function views(): array
    {
        return $this->views;
    }

    public function hasTriggers(): bool
    {
        return $this->hasTriggers;
    }

    public function hasRoutines(): bool
    {
        return $this->hasRoutines;
    }

    public function hasEvents(): bool
    {
        return $this->hasEvents;
    }

    public function dropStatements(): DropStatements
    {
        $routines = $this->hasRoutines ? [['name' => 'osc_p', 'type' => 'PROCEDURE']] : [];
        return DropStatements::fromObjects($this->tables, $this->views, $routines, $this->hasEvents ? ['osc_e'] : []);
    }
}
