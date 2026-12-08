<?php
namespace Tests\Cli\Extension;

use OSC\Cli\Extension\ExtensionContext;
use OSC\Extension\Output;
use OSC\Extension\Reporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExtensionContext::class)]
class ExtensionContextTest extends TestCase
{
    private function context(bool $isOffline): ExtensionContext
    {
        return new ExtensionContext(
            $this->createStub(Reporter::class),
            $this->createStub(Output::class),
            fn () => throw new \LogicException('Omeka S is not started in this test'),
            $isOffline,
        );
    }

    public function testIsOffline(): void
    {
        $this->assertTrue($this->context(true)->isOffline());
        $this->assertFalse($this->context(false)->isOffline());
    }
}
