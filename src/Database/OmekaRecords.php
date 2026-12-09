<?php

namespace OSC\Database;

use PDO;
use PDOException;

/**
 * What an Omeka S database says about the code it needs: the Omeka S version, the modules and their
 * versions, and the themes its sites use. Read without starting Omeka S.
 */
final readonly class OmekaRecords
{
    /** The SQLSTATE of a table that doesn't exist. */
    private const NO_SUCH_TABLE = '42S02';

    /**
     * @param array<string, string> $modules name => version
     * @param string[]              $themes  sorted
     */
    public function __construct(
        public ?string $version,
        public array $modules,
        public array $themes
    ) {
    }

    /** Read them from the database $pdo is connected to; a table that doesn't exist reads as empty. */
    public static function read(PDO $pdo): self
    {
        $version = self::rows($pdo, "SELECT value FROM setting WHERE id = 'version'", PDO::FETCH_COLUMN);
        $decoded = $version === [] ? null : json_decode((string) $version[0]);

        return new self(
            is_string($decoded) ? $decoded : null,
            self::rows($pdo, 'SELECT id, version FROM module ORDER BY id', PDO::FETCH_KEY_PAIR),
            self::rows($pdo, 'SELECT DISTINCT theme FROM site WHERE theme IS NOT NULL ORDER BY theme', PDO::FETCH_COLUMN)
        );
    }

    private static function rows(PDO $pdo, string $sql, int $mode): array
    {
        try {
            return $pdo->query($sql)->fetchAll($mode);
        } catch (PDOException $e) {
            if ($e->getCode() === self::NO_SUCH_TABLE) {
                return [];
            }
            throw $e;
        }
    }
}
