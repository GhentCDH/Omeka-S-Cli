<?php
namespace Tests\Blueprint;

use OSC\Blueprint\CoreInstaller;
use OSC\Cli\Reporter;
use OSC\Commands\AbstractCommand;
use OSC\Helper\Config\DatabaseConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CoreInstaller::class)]
#[UsesClass(DatabaseConfig::class)]
class CoreInstallerDatabaseTest extends TestCase
{
    public function testOtherDriversRequireAnInstalledInstanceEvenWithForce(): void
    {
        $command = $this->createMock(AbstractCommand::class);
        $command->method('resolveOmekaPath')->willReturn('/srv/omeka');
        $command->expects($this->once())->method('runInNewProcess')
            ->with(['core:status', '--is-installed'])->willReturn(1);

        $this->expectExceptionMessage('core:status exited with 1');
        (new CoreInstaller($command, $this->createStub(Reporter::class)))->assertExistingInstallDeployable(null, true);
    }

    public function testDeployingOntoAnUnreachableDatabaseSaysSo(): void
    {
        // --skip core: an unreachable database is a connection error, not "Omeka S is not installed"
        $command = $this->createStub(AbstractCommand::class);
        $command->method('resolveOmekaPath')->willReturn('/srv/omeka');
        $database = DatabaseConfig::fromValues('omeka', 'omeka', 'secret', '127.0.0.1', 1);

        $this->expectExceptionMessage("Cannot connect to database 'omeka' at '127.0.0.1'.");

        (new CoreInstaller($command, $this->createStub(Reporter::class)))->assertExistingInstallDeployable($database, true);
    }
}
