<?php

namespace OSC\Helper\Config;

use Exception;
use InvalidArgumentException;
use OSC\Helper\Path;
use PDO;
use PDOException;
use OSC\Helper\TemporaryFile;
use RuntimeException;

/**
 * Database credentials of an Omeka S instance, read from config/database.ini.
 *
 * Reading the ini file directly (instead of asking the Omeka service manager for a connection)
 * keeps the database commands usable on an instance that can not be bootstrapped anymore, which
 * is exactly the situation in which a backup or a restore is needed.
 *
 * MySQL and MariaDB only (MYSQL_DRIVERS); another driver is refused.
 */
class DatabaseConfig
{
    /** The drivers of a MySQL or MariaDB server; database.ini without a driver means pdo_mysql, as for Omeka S. */
    public const MYSQL_DRIVERS = ['pdo_mysql', 'mysqli'];

    /**
     * Seconds to wait for the database server to accept a connection, instead of pdo_mysql's 30: an
     * unreachable database fails quickly (also Omeka S's own connection, see OmekaInstanceFactory).
     */
    public const CONNECT_TIMEOUT = 5;

    private function __construct(
        private string $dbname,
        private string $user,
        private string $password,
        private string $host,
        private int $port,
        private ?string $unixSocket
    ) {
    }

    /**
     * Build a configuration from explicit values, for an instance that has none yet.
     *
     * @param string      $dbname     Database name
     * @param string      $user       Database user
     * @param string      $password   Database password
     * @param string      $host       Database host
     * @param int         $port       Database port
     * @param string|null $unixSocket Unix socket, when the connection does not use host and port
     *
     * @return self
     */
    public static function fromValues(
        string $dbname,
        string $user,
        string $password,
        string $host = 'localhost',
        int $port = 3306,
        ?string $unixSocket = null
    ): self {
        if (!$dbname) {
            throw new InvalidArgumentException('The database name is required.');
        }
        if (!$user) {
            throw new InvalidArgumentException('The database username is required.');
        }

        return new self($dbname, $user, $password, $host, $port ?: 3306, $unixSocket);
    }

    /**
     * @param array $overrides Optional 'host', 'port', 'dbname', 'username', 'password' overrides.
     */
    public static function fromOmekaPath(string $omekaPath, array $overrides = []): self
    {
        $configFile = rtrim($omekaPath, DIRECTORY_SEPARATOR) . '/config/database.ini';
        $config = [];

        if (file_exists($configFile)) {
            $config = Path::readIniFile($configFile, false, "Could not load the database configuration file '{$configFile}'");
        }

        $overrides = array_filter($overrides, fn($value) => $value !== null && $value !== '');

        $dbname = (string) ($overrides['dbname'] ?? $config['dbname'] ?? '');
        $user = (string) ($overrides['username'] ?? $config['user'] ?? '');
        $password = (string) ($overrides['password'] ?? $config['password'] ?? '');
        $host = (string) ($overrides['host'] ?? $config['host'] ?? 'localhost');
        $port = (int) ($overrides['port'] ?? $config['port'] ?? 3306);
        $socket = $config['unix_socket'] ?? null;
        $driver = self::otherDriver($config);

        if ($driver !== null) {
            throw new InvalidArgumentException(
                "'{$configFile}' uses the database driver '{$driver}': only MySQL and MariaDB (pdo_mysql or mysqli) are supported."
            );
        }
        if (!$config && (!$dbname || !$user)) {
            throw new InvalidArgumentException(
                "Could not read the database configuration from '{$configFile}'. Create it with 'config:create-db-ini'."
            );
        }
        if (!$dbname) {
            throw new InvalidArgumentException('The database name is required.');
        }
        if (!$user) {
            throw new InvalidArgumentException('The database username is required.');
        }

        return new self($dbname, $user, $password, $host, $port ?: 3306, $socket ? (string) $socket : null);
    }

    /**
     * Whether the config/database.ini of $omekaPath configures a database: a MySQL one with a dbname and a
     * user, or one of another driver (its own settings). A missing file, or Omeka's empty template, does
     * not. A file that cannot be read or parsed is an error, never "not configured": that would overwrite it.
     *
     * @throws RuntimeException When the file exists but cannot be read or parsed
     */
    public static function isConfiguredAt(string $omekaPath): bool
    {
        $configFile = rtrim($omekaPath, DIRECTORY_SEPARATOR) . '/config/database.ini';
        if (!file_exists($configFile)) {
            return false;
        }
        $config = Path::readIniFile($configFile, false, "Could not load the database configuration file '{$configFile}'");
        return self::otherDriver($config) !== null || (!empty($config['dbname']) && !empty($config['user']));
    }

    /** The driver a database.ini names when it is not MySQL's, else null (none means MySQL). */
    private static function otherDriver(array $config): ?string
    {
        $driver = (string) ($config['driver'] ?? '');
        return $driver === '' || in_array($driver, self::MYSQL_DRIVERS, true) ? null : $driver;
    }

    public function getDbname(): string
    {
        return $this->dbname;
    }

    public function getUser(): string
    {
        return $this->user;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getPort(): int
    {
        return $this->port;
    }

    public function getUnixSocket(): ?string
    {
        return $this->unixSocket;
    }

    public function getDsn(): string
    {
        $parts = $this->unixSocket
            ? ['unix_socket=' . $this->unixSocket]
            : ['host=' . $this->host, 'port=' . $this->port];
        $parts[] = 'dbname=' . $this->dbname;
        $parts[] = 'charset=utf8mb4';

        return 'mysql:' . implode(';', $parts);
    }

    /**
     * A new connection to this database. Like fromOmekaPath(), a deliberate IO method on this value
     * object.
     *
     * @throws PDOException When the server can't be reached within CONNECT_TIMEOUT seconds, or refuses
     */
    public function connect(): PDO
    {
        return new PDO($this->getDsn(), $this->user, $this->password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => self::CONNECT_TIMEOUT,
        ]);
    }

    /**
     * Write these credentials as an Omeka S config/database.ini file.
     *
     * @param string $path Destination file
     *
     * @return void
     *
     * @throws Exception If the file can not be written
     */
    public function writeIniFile(string $path): void
    {
        $escape = fn(string $value) => self::escapeIniValue($value);
        $contents = <<<INI
            user = "{$escape($this->user)}"
            password = "{$escape($this->password)}"
            dbname = "{$escape($this->dbname)}"
            host = "{$escape($this->host)}"
            port = {$this->port}
            ; Uncomment and configure if using a Unix socket
            ; unix_socket = "/path/to/mysql.sock"
            ; Additional options
            ; log_path = ""
            INI;

        Path::writeFile($path, $contents, "Could not write the database configuration file '{$path}'");
    }

    /**
     * Escape a value for a double quoted database.ini entry.
     *
     * The file is read back with parse_ini_file(), by this tool and by Omeka S itself through
     * Laminas\Config\Reader\Ini. That parser expands ${...} from the environment, so a password
     * holding a dollar sign would come back altered, or not parse at all. Escaping the dollar
     * along with the backslash and the double quote keeps every value intact.
     *
     * Note this is not the escaping used for the mysql defaults file below: that one is read by
     * the mysql client, which has its own option file syntax.
     *
     * @param string $value Raw value
     *
     * @return string Escaped value
     */
    private static function escapeIniValue(string $value): string
    {
        return addcslashes($value, '"\\$');
    }

    /**
     * Write a temporary mysql defaults file holding the credentials.
     *
     * Passing the password with --password would expose it in the process list (ps, /proc), so it
     * is handed over in a file that only the current user can read. The caller removes it (it is also
     * removed when the run ends, however it ends: TemporaryFile), and must pass it as the *first*
     * argument of the mysql client: --defaults-file=<path> (the only option file read, so ~/.my.cnf
     * can't override it).
     *
     * @throws RuntimeException When the file can't be written
     */
    public function writeDefaultsFile(): TemporaryFile
    {
        $lines = [
            '[client]',
            'user=' . self::quoteOptionValue($this->user),
            'password=' . self::quoteOptionValue($this->password),
        ];
        if ($this->unixSocket) {
            $lines[] = 'socket=' . self::quoteOptionValue($this->unixSocket);
        } else {
            $lines[] = 'host=' . self::quoteOptionValue($this->host);
            $lines[] = 'port=' . $this->port;
        }
        $content = implode("\n", $lines) . "\n";

        $file = TemporaryFile::create(sys_get_temp_dir(), 'osc_mysql_');
        try {
            if (fwrite($file->handle(), $content) !== strlen($content)) {
                throw new RuntimeException('Unable to write the temporary database credentials file.');
            }
            $file->close();
        } catch (RuntimeException $e) {
            $file->remove();
            throw $e;
        }
        return $file;
    }

    /**
     * A value for the mysql defaults file, in double quotes.
     *
     * Unquoted, a '#' starts a comment and leading or trailing spaces are dropped. Inside double
     * quotes the clients (mariadb, mysql 8.0 and 8.4) read a backslash escape for the backslash, the
     * double quote and the newline.
     */
    private static function quoteOptionValue(string $value): string
    {
        return '"' . strtr($value, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n']) . '"';
    }
}
