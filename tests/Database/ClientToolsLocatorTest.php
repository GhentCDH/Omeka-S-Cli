<?php
namespace Tests\Database;

use OSC\Database\ClientTools;
use OSC\Database\ClientToolsLocator;
use OSC\Database\ClientToolsNotFoundException;
use OSC\Helper\ProcessResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ClientToolsLocator::class)]
#[CoversClass(ClientToolsNotFoundException::class)]
#[UsesClass(ClientTools::class)]
#[UsesClass(ProcessResult::class)]
class ClientToolsLocatorTest extends TestCase
{
    /** A finder that knows the given tools, in /usr/bin. */
    private function finder(string ...$tools): \Closure
    {
        return fn (string $name) => in_array($name, $tools, true) ? "/usr/bin/{$name}" : null;
    }

    public function testMariaDbToolsComeFirst(): void
    {
        $locator = new ClientToolsLocator(new FakeProcessRunner(), $this->finder('mariadb-dump', 'mariadb', 'mysqldump', 'mysql'));
        $tools = $locator->locate();
        $this->assertSame('/usr/bin/mariadb-dump', $tools->dumpTool());
        $this->assertSame('/usr/bin/mariadb', $tools->client());
    }

    public function testMySqlToolsAreTheFallback(): void
    {
        $locator = new ClientToolsLocator(new FakeProcessRunner(), $this->finder('mysqldump', 'mysql'));
        $tools = $locator->locate();
        $this->assertSame('/usr/bin/mysqldump', $tools->dumpTool());
        $this->assertSame('/usr/bin/mysql', $tools->client());
    }

    public function testAHalfPairIsNotUsed(): void
    {
        $locator = new ClientToolsLocator(new FakeProcessRunner(), $this->finder('mariadb-dump', 'mysql'));
        $this->expectException(ClientToolsNotFoundException::class);
        $this->expectExceptionMessage(
            'Neither mariadb-dump and mariadb nor mysqldump and mysql were found. '
            . 'Install the MariaDB client tools (Debian/Ubuntu: apt install mariadb-client).'
        );
        $locator->locate();
    }

    public function testNoProcessesNoTools(): void
    {
        $locator = new ClientToolsLocator(new FakeProcessRunner(canRun: false), $this->finder('mariadb-dump', 'mariadb'));
        $this->expectException(ClientToolsNotFoundException::class);
        $this->expectExceptionMessage(
            'The database commands run mariadb-dump/mysqldump, but this PHP cannot start processes (proc_open is disabled).'
        );
        $locator->locate();
    }
}
