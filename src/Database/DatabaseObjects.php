<?php

namespace OSC\Database;

/**
 * The objects of one MySQL/MariaDB database: what an export dumps and what an import replaces.
 */
interface DatabaseObjects
{
    /** The database's name. */
    public function name(): string;

    /** The server's version string (e.g. '11.4.5-MariaDB-ubu2404' or '8.4.3'). */
    public function serverVersion(): string;

    /** @return string[] the tables (not the views), sorted */
    public function tables(): array;

    /** @return string[] the views, sorted */
    public function views(): array;

    public function hasTriggers(): bool;

    /** Whether it holds stored procedures or functions. */
    public function hasRoutines(): bool;

    /** Whether it holds events; false when the user may not read them. */
    public function hasEvents(): bool;

    /**
     * Drop every view, table, routine and event (a table's triggers go with it); the database itself stays.
     *
     * @return array{tables: int, views: int, routines: int, events: int} how many of each were dropped
     */
    public function dropAll(): array;
}
