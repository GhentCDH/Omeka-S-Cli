<?php
namespace Tests\Omeka;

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
}
