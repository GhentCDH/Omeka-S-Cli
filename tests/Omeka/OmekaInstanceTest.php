<?php
namespace Tests\Omeka;

use OSC\Exceptions\OmekaNotInstalledException;
use OSC\Omeka\OmekaInstance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeOmekaInstance;

#[CoversClass(OmekaInstance::class)]
#[UsesClass(OmekaNotInstalledException::class)]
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
}
