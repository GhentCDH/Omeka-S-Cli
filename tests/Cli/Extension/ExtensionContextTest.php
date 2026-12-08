<?php
namespace Tests\Cli\Extension;

use OSC\Cli\Extension\ExtensionContext;
use OSC\Extension\Output;
use OSC\Extension\Reporter;
use OSC\Omeka\OmekaContext;
use OSC\Omeka\OmekaInstance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExtensionContext::class)]
class ExtensionContextTest extends TestCase
{
    private function context(OmekaContext $omekaContext, bool $isOffline = false): ExtensionContext
    {
        return new ExtensionContext($this->createStub(Reporter::class), $this->createStub(Output::class), $omekaContext, $isOffline);
    }

    public function testIsOffline(): void
    {
        $this->assertTrue($this->context($this->createStub(OmekaContext::class), true)->isOffline());
        $this->assertFalse($this->context($this->createStub(OmekaContext::class), false)->isOffline());
    }

    /** Omeka S is the installed instance of the run's Omeka S context, started only when a command asks for it. */
    public function testOmekaIsTheContextsInstalledInstance(): void
    {
        $instance = $this->createStub(OmekaInstance::class);
        $omekaContext = $this->createMock(OmekaContext::class);
        $omekaContext->expects($this->once())->method('installedInstance')->willReturn($instance);
        $context = $this->context($omekaContext);
        $this->assertSame($instance, $context->omeka());
    }
}
