<?php
namespace Tests\Commands;

use OSC\Cli\ColorMode;
use OSC\Cli\Colors;
use OSC\Commands\AbstractCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AbstractCommand::class)]
class ColorOptionTest extends TestCase
{
    protected function tearDown(): void
    {
        Colors::reset();
    }

    private function command(): AbstractCommand
    {
        return new class ('test:color') extends AbstractCommand {
            public function execute(): void
            {
            }
        };
    }

    public function testTheColorOptionSetsTheMode(): void
    {
        $this->command()->parse(['omeka-s-cli', '--color', 'never']);
        $this->assertSame(ColorMode::Never, Colors::mode());

        $this->command()->parse(['omeka-s-cli', '--color=always']);
        $this->assertSame(ColorMode::Always, Colors::mode());
    }

    public function testWithoutTheOptionTheModeIsAuto(): void
    {
        $this->command()->parse(['omeka-s-cli']);
        $this->assertSame(ColorMode::Auto, Colors::mode());
    }

    public function testAnInvalidValueIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid --color value 'sometimes': use auto, always or never.");
        $this->command()->parse(['omeka-s-cli', '--color', 'sometimes']);
    }

    public function testAMissingValueIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid --color value '': use auto, always or never.");
        $this->command()->parse(['omeka-s-cli', '--color']);
    }
}
