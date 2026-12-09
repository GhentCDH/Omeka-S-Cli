<?php
namespace Tests\Database;

use OSC\Database\DatabaseObjects;

/**
 * A database with fixed objects. dropAll() empties it and counts; $onDropAll lets a test see when.
 */
final class FakeDatabase implements DatabaseObjects
{
    public int $dropAllCalls = 0;

    /**
     * @param string[] $tables
     * @param string[] $views
     */
    public function __construct(
        private array $tables = ['item', 'resource', 'session'],
        private array $views = [],
        private bool $hasTriggers = false,
        private bool $hasRoutines = false,
        private bool $hasEvents = false,
        private readonly string $name = 'omeka',
        private readonly string $serverVersion = '11.4.5-MariaDB',
        private readonly ?\Closure $onDropAll = null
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

    public function dropAll(): array
    {
        $this->dropAllCalls++;
        $this->onDropAll?->__invoke();
        $dropped = [
            'tables' => count($this->tables),
            'views' => count($this->views),
            'routines' => $this->hasRoutines ? 1 : 0,
            'events' => $this->hasEvents ? 1 : 0,
        ];
        $this->tables = $this->views = [];
        $this->hasTriggers = $this->hasRoutines = $this->hasEvents = false;
        return $dropped;
    }
}
