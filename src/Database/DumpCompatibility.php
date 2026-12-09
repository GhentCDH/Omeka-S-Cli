<?php

namespace OSC\Database;

/**
 * Makes a dump of any tool loadable into this instance's database, by the start of each line (D16):
 *
 * - the statements that create, drop or switch to the one database the dump names are left out, so
 *   the client stays in the target database;
 * - a DEFINER naming a user becomes DEFINER=CURRENT_USER: that user rarely exists on the target, and
 *   only an administrator may name another one;
 * - SET @@GLOBAL.GTID_PURGED (over every line up to its ';') and SET @@SESSION.SQL_LOG_BIN are left
 *   out: they need administrator rights;
 * - ALTER DATABASE/SCHEMA is left out: the tools write it to give a routine, trigger or event the
 *   source database's collation, and the target keeps its own (D3).
 *
 * A line left out becomes an empty line, so the client's "at line N" is the line of the file. Every
 * other line, and every piece of a line but its start, passes unchanged. The result comes in blocks
 * of about DumpFile::BLOCK bytes, for the client's input.
 */
final class DumpCompatibility
{
    /** @param string|null $dumpDatabase The database the dump's statements name (DumpFile::verify()), if any */
    public function __construct(private readonly ?string $dumpDatabase)
    {
    }

    /**
     * @param iterable<LinePiece> $pieces
     *
     * @return \Generator<string>
     */
    public function blocks(iterable $pieces): \Generator
    {
        $block = '';
        $isInGtidPurged = false;
        $isLeavingOutLine = false;
        foreach ($pieces as $piece) {
            if ($piece->isLineStart) {
                $isLeavingOutLine = $isInGtidPurged || $this->isLeftOut($piece->text);
                if (DumpLines::isGtidPurged($piece->text)) {
                    $isInGtidPurged = true;
                }
                $text = $isLeavingOutLine ? '' : DumpLines::withCurrentUserAsDefiner($piece->text);
            } else {
                $text = $isLeavingOutLine ? '' : $piece->text;
            }
            if ($isLeavingOutLine && str_ends_with($piece->text, "\n")) {
                $text = "\n";
            }

            if ($isInGtidPurged && str_ends_with($piece->text, "\n") && str_ends_with(rtrim($piece->text), ';')) {
                $isInGtidPurged = false;
            }

            $block .= $text;
            if (strlen($block) >= DumpFile::BLOCK) {
                yield $block;
                $block = '';
            }
        }
        if ($block !== '') {
            yield $block;
        }
    }

    private function isLeftOut(string $lineStart): bool
    {
        if (DumpLines::isGtidPurged($lineStart) || DumpLines::isSqlLogBin($lineStart) || DumpLines::isAlterDatabase($lineStart)) {
            return true;
        }
        $named = DumpLines::databaseNamedBy($lineStart);
        return $named !== null && $named === $this->dumpDatabase;
    }
}
