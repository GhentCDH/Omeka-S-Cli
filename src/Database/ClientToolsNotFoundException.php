<?php

namespace OSC\Database;

use RuntimeException;

/**
 * The MySQL/MariaDB client tools the database commands run can't be used here.
 */
final class ClientToolsNotFoundException extends RuntimeException
{
    public static function missing(): self
    {
        return new self(
            'Neither mariadb-dump and mariadb nor mysqldump and mysql were found. '
            . 'Install the MariaDB client tools (Debian/Ubuntu: apt install mariadb-client).'
        );
    }

    public static function cannotStartProcesses(): self
    {
        return new self(
            'The database commands run mariadb-dump/mysqldump, but this PHP cannot start processes (proc_open is disabled).'
        );
    }
}
