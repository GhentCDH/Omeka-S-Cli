<?php
namespace Tests\Cli\Extension;

use OSC\Cli\Extension\DiscoveredExtensions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DiscoveredExtensions::class)]
class DiscoveredExtensionsTest extends TestCase
{
    private function found(): DiscoveredExtensions
    {
        return new DiscoveredExtensions(
            [],
            ['Module Demo: Demo\Cli\Hijack is left out: …', 'Module Broken: its extension commands are left out: …'],
            ['demo:hijack' => 'demo:hijack is provided by module Demo, but is left out: …'],
            ['Module Broken: its extension commands are left out: …'],
        );
    }

    public function testALeftOutNameGetsItsOwnReason(): void
    {
        $this->assertSame(['demo:hijack is provided by module Demo, but is left out: …'], $this->found()->notFoundReasons('demo:hijack'));
    }

    /** Any other name may be one of the commands of a module left out before their names were known. */
    public function testAnotherNameGetsTheModuleReasons(): void
    {
        $this->assertSame(['Module Broken: its extension commands are left out: …'], $this->found()->notFoundReasons('demo:other'));
    }

    public function testAFailedLoadHasNothingButItsFailure(): void
    {
        $failure = new \RuntimeException('Failed to initialize Omeka S instance: no database');
        $found = DiscoveredExtensions::failed($failure);
        $this->assertSame([], $found->commands());
        $this->assertSame([], $found->warnings());
        $this->assertSame($failure, $found->failure());
        $this->assertSame(
            ['Extension commands could not be loaded: Failed to initialize Omeka S instance: no database'],
            $found->notFoundReasons('demo:list')
        );
    }

    public function testASuccessfulLoadHasNoFailure(): void
    {
        $this->assertNull($this->found()->failure());
    }
}
