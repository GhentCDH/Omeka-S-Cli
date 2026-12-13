<?php
namespace Tests\Helper\Config;

use OSC\Helper\Config\DatabaseConfig;
use OSC\Helper\Path;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(DatabaseConfig::class)]
#[UsesClass(Path::class)]
class DatabaseConfigTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/database_config_' . uniqid();
        mkdir("{$this->dir}/config", 0700, true);
    }

    protected function tearDown(): void
    {
        if (is_file("{$this->dir}/config/database.ini")) {
            chmod("{$this->dir}/config/database.ini", 0600);
        }
        Path::removeFolder($this->dir);
    }

    private function ini(string $contents): string
    {
        file_put_contents("{$this->dir}/config/database.ini", $contents);
        return "{$this->dir}/config/database.ini";
    }

    public function testReadsTheCredentialsFromDatabaseIni(): void
    {
        file_put_contents("{$this->dir}/config/database.ini", "user = \"omeka\"\npassword = \"secret\"\ndbname = \"omeka_db\"\nhost = \"db\"\n");
        $config = DatabaseConfig::fromOmekaPath($this->dir);
        $this->assertStringContainsString('dbname=omeka_db', $config->getDsn());
    }

    public function testConnectReportsAServerThatRefuses(): void
    {
        // port 1: refused at once, so the test pins the exception, not the timeout
        $config = DatabaseConfig::fromValues('omeka', 'omeka', 'secret', '127.0.0.1', 1);
        $this->expectException(\PDOException::class);
        $config->connect();
    }

    public function testABrokenDatabaseIniNamesTheFileAndTheSyntaxError(): void
    {
        $path = "{$this->dir}/config/database.ini";
        file_put_contents($path, "user = \"x\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Could not load the database configuration file '{$path}': syntax error");
        DatabaseConfig::fromOmekaPath($this->dir);
    }

    /** A '#' unquoted starts a comment in a MySQL option file; quotes and backslashes are escaped inside the quotes. */
    public function testTheDefaultsFileQuotesEveryValue(): void
    {
        $config = DatabaseConfig::fromValues('omeka', 'osc', 'a#b"c\'d\\e f ', 'db', 3307);
        $lines = $this->defaultsFileLines($config);
        $this->assertSame(['[client]', 'user="osc"', 'password="a#b\\"c\'d\\\\e f "', 'host="db"', 'port=3307'], $lines);
    }

    public function testTheDefaultsFileIsPrivate(): void
    {
        $file = DatabaseConfig::fromValues('omeka', 'osc', 'secret', 'db')->writeDefaultsFile();
        try {
            $this->assertSame(0600, fileperms($file->path()) & 0777);
        } finally {
            $file->remove();
        }
    }

    public function testASocketReplacesHostAndPort(): void
    {
        $config = DatabaseConfig::fromValues('omeka', 'osc', 'secret', 'db', 3306, '/run/mysqld/mysqld.sock');
        $lines = $this->defaultsFileLines($config);
        $this->assertContains('socket="/run/mysqld/mysqld.sock"', $lines);
        $this->assertSame([], preg_grep('/^(host|port)=/', $lines));
    }

    public function testAnotherDriverIsRefused(): void
    {
        $path = $this->ini("driver = \"pdo_sqlite\"\npath = \"/data/omeka.db\"\n");
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("'{$path}' uses the database driver 'pdo_sqlite': only MySQL and MariaDB (pdo_mysql or mysqli) are supported.");
        DatabaseConfig::fromOmekaPath($this->dir);
    }

    public function testAMissingIniSaysHowToCreateIt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Could not read the database configuration from '{$this->dir}/config/database.ini'. Create it with 'config:create-db-ini'.");
        DatabaseConfig::fromOmekaPath($this->dir);
    }

    public function testTheMysqlDriversAreAccepted(): void
    {
        foreach (['pdo_mysql', 'mysqli'] as $driver) {
            $this->ini("driver = \"{$driver}\"\nuser = \"omeka\"\ndbname = \"omeka\"\n");
            $this->assertStringContainsString('dbname=omeka', DatabaseConfig::fromOmekaPath($this->dir)->getDsn());
        }
    }

    public function testAMissingIniConfiguresNoDatabase(): void
    {
        $this->assertFalse(DatabaseConfig::isConfiguredAt($this->dir));
    }

    public function testTheShippedTemplateConfiguresNoDatabase(): void
    {
        $this->ini("user = \"\"\npassword = \"\"\ndbname = \"\"\nhost = \"\"\n");
        $this->assertFalse(DatabaseConfig::isConfiguredAt($this->dir));
    }

    public function testAFilledIniConfiguresADatabase(): void
    {
        $this->ini("user = \"omeka\"\npassword = \"x\"\ndbname = \"omeka\"\nhost = \"db\"\n");
        $this->assertTrue(DatabaseConfig::isConfiguredAt($this->dir));
    }

    public function testASqliteIniConfiguresADatabase(): void
    {
        $this->ini("driver = \"pdo_sqlite\"\npath = \"/data/omeka.db\"\n");
        $this->assertTrue(DatabaseConfig::isConfiguredAt($this->dir));
    }

    public function testAMysqlDriverWithoutCredentialsConfiguresNoDatabase(): void
    {
        $this->ini("driver = \"pdo_mysql\"\nuser = \"\"\ndbname = \"\"\n");
        $this->assertFalse(DatabaseConfig::isConfiguredAt($this->dir));
    }

    public function testABrokenIniIsAnError(): void
    {
        $path = $this->ini("user = \"x\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Could not load the database configuration file '{$path}': syntax error");
        DatabaseConfig::isConfiguredAt($this->dir);
    }

    public function testAnUnreadableIniIsAnError(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can read any file');
        }
        $path = $this->ini("user = \"omeka\"\ndbname = \"omeka\"\n");
        chmod($path, 0000);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Could not load the database configuration file '{$path}': Permission denied.");
        DatabaseConfig::isConfiguredAt($this->dir);
    }

    /** @return string[] */
    private function defaultsFileLines(DatabaseConfig $config): array
    {
        $file = $config->writeDefaultsFile();
        try {
            return file($file->path(), FILE_IGNORE_NEW_LINES);
        } finally {
            $file->remove();
        }
    }
}
