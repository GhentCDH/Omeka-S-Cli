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
        Path::removeFolder($this->dir);
    }

    public function testReadsTheCredentialsFromDatabaseIni(): void
    {
        file_put_contents("{$this->dir}/config/database.ini", "user = \"omeka\"\npassword = \"secret\"\ndbname = \"omeka_db\"\nhost = \"db\"\n");
        $config = DatabaseConfig::fromOmekaPath($this->dir);
        $this->assertStringContainsString('dbname=omeka_db', $config->getDsn());
    }

    public function testSyncOnlyDelegatesExplicitNonMysqlDrivers(): void
    {
        $path = "{$this->dir}/config/database.ini";
        foreach (['', 'driver = pdo_mysql'] as $driver) {
            file_put_contents($path, "user = omeka\ndbname = omeka_db\n{$driver}");
            $this->assertSame('omeka_db', DatabaseConfig::forSync($this->dir)->getDbname());
        }

        file_put_contents($path, 'driver = custom');
        $this->assertNull(DatabaseConfig::forSync($this->dir));
        $this->expectException(\InvalidArgumentException::class);
        DatabaseConfig::fromOmekaPath($this->dir);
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
