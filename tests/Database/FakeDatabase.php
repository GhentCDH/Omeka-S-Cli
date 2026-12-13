<?php
namespace Tests\Database;

use OSC\Database\DatabaseObjects;
use OSC\Database\DropStatements;

/**
 * A database with fixed objects.
 */
final class FakeDatabase implements DatabaseObjects
{
    /** Whether dropAll() ran. */
    public bool $droppedAll = false;

    /**
     * @param string[] $tables
     * @param string[] $views
     */
    public function __construct(
        private array $tables = ['item', 'resource', 'session'],
        private array $views = [],
        private readonly bool $hasRoutines = false,
        private readonly bool $hasEvents = false,
        private readonly string $name = 'omeka'
    ) {
        sort($this->tables);
        sort($this->views);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function tables(): array
    {
        return $this->tables;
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

    public function dropAll(): DropStatements
    {
        $this->droppedAll = true;
        return $this->dropStatements();
    }
}
