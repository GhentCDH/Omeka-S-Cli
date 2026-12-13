<?php

namespace OSC\Database;

/**
 * What emptying a database dropped, as the line db:import and db:clear report. DropStatements says what
 * is dropped; this says it to the user.
 */
final readonly class EmptiedDatabaseMessage
{
    public function __construct(private string $databaseName, private DropStatements $drops)
    {
    }

    public function text(): string
    {
        return sprintf(
            "Emptied database '%s': %d table(s), %d view(s), %d routine(s), %d event(s) dropped.",
            $this->databaseName,
            $this->drops->tables,
            $this->drops->views,
            $this->drops->routines,
            $this->drops->events
        );
    }
}
