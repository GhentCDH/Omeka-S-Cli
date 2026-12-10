<?php

namespace OSC\Database;

/**
 * Recognises the lines of a dump that the import checks or changes, by how the line starts.
 *
 * Dump tools write one statement per line, or a statement over several lines with each table row on
 * a line of its own that starts with '(' (mariadb-dump). They escape newlines in values, so a value
 * never starts a line: a line that starts like a statement is one. No SQL is parsed.
 */
final class DumpLines
{
    /** An optional MySQL version comment opening the line: '/*!40000 '. */
    private const VERSIONED = '(?:\/\*!\d+\s+)?';

    private const CREATE_TABLE = '/^' . self::VERSIONED . 'CREATE\s+(?:TEMPORARY\s+)?TABLE\b/i';

    /** CREATE/DROP DATABASE/SCHEMA, or USE, then the name: backticked, or bare. */
    private const DATABASE_STATEMENT = '/^(?:' . self::VERSIONED . '(?:CREATE|DROP)\s+(?:DATABASE|SCHEMA)|USE)\s+'
        . '(?:\/\*!\d+\s+)?(?:IF\s+(?:NOT\s+)?EXISTS\s*)?(?:\*\/\s*)?'
        . '(`(?:[^`]|``)*`|[^\s;`*\/]+)/i';

    /** The statements that may carry a DEFINER: CREATE/ALTER (also versioned), and a view's '/*!50013 DEFINER=…' line. */
    private const DEFINER_STATEMENT = '/^(?:' . self::VERSIONED . '(?:CREATE|ALTER)\b|\/\*!\d+\s+DEFINER\s*=)/i';

    private const GTID_PURGED = '/^SET\s+@@GLOBAL\.GTID_PURGED\b/i';

    private const SQL_LOG_BIN = '/^SET\s+@@SESSION\.SQL_LOG_BIN\b/i';

    /** mysqldump/mariadb-dump switch the database's collation around a routine, trigger or event created under another one. */
    private const ALTER_DATABASE = '/^' . self::VERSIONED . 'ALTER\s+(?:DATABASE|SCHEMA)\b/i';

    public static function isCreateTable(string $line): bool
    {
        return preg_match(self::CREATE_TABLE, $line) === 1;
    }

    /** The database a CREATE/DROP DATABASE or USE statement names, or null when $line is no such statement. */
    public static function databaseNamedBy(string $line): ?string
    {
        if (preg_match(self::DATABASE_STATEMENT, $line, $match) !== 1) {
            return null;
        }
        $name = $match[1];
        if (str_starts_with($name, '`')) {
            $name = str_replace('``', '`', substr($name, 1, -1));
        }
        return $name;
    }

    /** $line with every DEFINER clause naming a user replaced by DEFINER=CURRENT_USER; rows are never changed. */
    public static function withCurrentUserAsDefiner(string $line): string
    {
        if (preg_match(self::DEFINER_STATEMENT, $line) !== 1) {
            return $line;
        }
        $line = preg_replace('~DEFINER\s*=\s*`(?:[^`]|``)+`@`(?:[^`]|``)+`~i', 'DEFINER=CURRENT_USER', $line);
        return preg_replace('~DEFINER\s*=\s*[^\s`]+@[^\s`*]+~i', 'DEFINER=CURRENT_USER', $line);
    }

    /** Whether $line starts a SET @@GLOBAL.GTID_PURGED statement, which may span lines. */
    public static function isGtidPurged(string $line): bool
    {
        return preg_match(self::GTID_PURGED, $line) === 1;
    }

    public static function isAlterDatabase(string $line): bool
    {
        return preg_match(self::ALTER_DATABASE, $line) === 1;
    }

    public static function isSqlLogBin(string $line): bool
    {
        return preg_match(self::SQL_LOG_BIN, $line) === 1;
    }
}
