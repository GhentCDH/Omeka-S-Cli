<?php
namespace Tests\Omeka;

use OSC\Exceptions\OmekaDatabaseUnreachableException;
use OSC\Exceptions\OmekaNeedsMigrationException;
use OSC\Exceptions\OmekaNotInstalledException;
use OSC\Omeka\OmekaInstance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeOmekaInstance;

#[CoversClass(OmekaInstance::class)]
#[UsesClass(OmekaNotInstalledException::class)]
#[UsesClass(OmekaNeedsMigrationException::class)]
#[UsesClass(OmekaDatabaseUnreachableException::class)]
class OmekaInstanceTest extends TestCase
{
    use FakeOmekaInstance;

    public function testAnInstalledOmekaSPasses(): void
    {
        $this->fakeOmekaInstance('/var/www/omeka-s')->assertInstalled();
        $this->addToAssertionCount(1);
    }

    public function testAnOmekaSThatIsNotInstalledIsRefused(): void
    {
        $this->expectException(OmekaNotInstalledException::class);
        $this->expectExceptionMessage('Omeka S is not installed.');
        $this->fakeOmekaInstance('/var/www/omeka-s', isInstalled: false)->assertInstalled();
    }

    public function testAnUpToDateOmekaSIsReady(): void
    {
        $this->fakeOmekaInstance('/var/www/omeka-s')->assertReady();
        $this->addToAssertionCount(1);
    }

    public function testAnOmekaSThatIsNotInstalledIsNotReady(): void
    {
        $this->expectException(OmekaNotInstalledException::class);
        $this->fakeOmekaInstance('/var/www/omeka-s', isInstalled: false)->assertReady();
    }

    public function testPendingMigrationsAreRefused(): void
    {
        $this->expectException(OmekaNeedsMigrationException::class);
        $this->expectExceptionMessage('Run core:migrate first.');
        $this->fakeOmekaInstance('/var/www/omeka-s', needsVersionUpdate: true, needsMigration: true)->assertReady();
    }

    /** A release without schema changes: only the installed version label is behind. */
    public function testAnOutdatedVersionLabelWithoutMigrationsIsReady(): void
    {
        $this->fakeOmekaInstance('/var/www/omeka-s', needsVersionUpdate: true)->assertReady();
        $this->addToAssertionCount(1);
    }

    public function testAnInstalledOmekaSIsNotCheckedAgain(): void
    {
        // installed: the connection is never asked (it would throw)
        $this->assertTrue($this->fakeOmekaInstance('/var/www/omeka-s', connectionError: new \RuntimeException('x'))->isInstalled());
    }

    public function testAnEmptyReachableDatabaseIsNotInstalled(): void
    {
        $this->assertFalse($this->fakeOmekaInstance('/var/www/omeka-s', isInstalled: false)->isInstalled());
    }

    /** Omeka S takes any failure of its module query for "not installed"; a database it can't reach is an error. */
    public function testAnUnreachableDatabaseIsAnError(): void
    {
        $this->expectException(OmekaDatabaseUnreachableException::class);
        $this->expectExceptionMessage("Cannot connect to the database of Omeka S: Access denied for user 'omeka'");
        $this->fakeOmekaInstance(
            '/var/www/omeka-s',
            isInstalled: false,
            connectionError: new \RuntimeException("Access denied for user 'omeka'")
        )->isInstalled();
    }

    public function testTheGuardReportsAnUnreachableDatabase(): void
    {
        $this->expectException(OmekaDatabaseUnreachableException::class);
        $this->fakeOmekaInstance('/var/www/omeka-s', isInstalled: false, connectionError: new \RuntimeException('refused'))->assertInstalled();
    }
}
