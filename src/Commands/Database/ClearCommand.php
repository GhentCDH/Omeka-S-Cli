<?php

namespace OSC\Commands\Database;

use OSC\Database\EmptiedDatabaseMessage;
use OSC\Exceptions\WarningException;
use RuntimeException;

/**
 * Empties the Omeka S database: every view, table, routine and event is dropped, the database stays.
 * Over PDO, so it needs no client tools. blueprint:deploy runs it for its (deprecated) --force reset.
 */
class ClearCommand extends AbstractDatabaseCommand
{
    public function __construct()
    {
        parent::__construct('db:clear', 'Empty the Omeka S database: drop every table, view, routine and event');
        $this->option('-f --force', 'Do not ask for confirmation', 'boolval', false);
        $this->usage(
            'db:clear<eol/>'
            . 'db:clear --force'
        );
    }

    public function execute(bool $force = false): void
    {
        $this->confirmClear($force);

        $database = $this->database();
        $drops = $database->dropAll();
        $this->info((new EmptiedDatabaseMessage($database->name(), $drops))->text());
        $this->success("Database '{$database->name()}' cleared.");
    }

    /**
     * Ask on the terminal, unless --force; without either, refuse before touching the database.
     *
     * @throws RuntimeException When there is no terminal to ask on and no --force
     * @throws WarningException When the answer is no
     */
    private function confirmClear(bool $force): void
    {
        if ($force) {
            return;
        }
        if (!$this->isInputATerminal()) {
            throw new RuntimeException("db:clear drops everything in the database: confirm with --force when it can't ask (no terminal).");
        }
        $question = sprintf(
            "This drops every table, view, routine and event of database '%s' (%s).",
            $this->databaseConfig()->getDbname(),
            $this->getOmekaPath()
        );
        if (!$this->io()->confirm("{$question} Continue?", 'n')) {
            throw new WarningException('Clear cancelled.');
        }
    }

    /** Whether standard input is a terminal: the confirmation can be asked there. */
    protected function isInputATerminal(): bool
    {
        return stream_isatty(STDIN);
    }
}
