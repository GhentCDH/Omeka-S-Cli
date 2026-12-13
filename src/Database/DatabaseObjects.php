<?php

namespace OSC\Database;

/**
 * The objects of one MySQL/MariaDB database: what an export dumps, what an import replaces and what
 * db:clear drops.
 */
interface DatabaseObjects
{
    /** The database's name. */
    public function name(): string;

    /** @return string[] the tables (not the views), sorted */
    public function tables(): array;

    /** Whether it holds events; false when the user may not read them. */
    public function hasEvents(): bool;

    /** The SQL that drops every view, table, routine and event (a table's triggers go with it); the database stays. */
    public function dropStatements(): DropStatements;

    /**
     * Drop every view, table, routine and event now, one statement at a time on this connection.
     *
     * @return DropStatements What was dropped
     */
    public function dropAll(): DropStatements;
}
