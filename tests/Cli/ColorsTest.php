<?php
namespace Tests\Cli;

use OSC\Cli\ColorMode;
use OSC\Cli\Colors;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Colors::class)]
#[CoversClass(ColorMode::class)]
class ColorsTest extends TestCase
{
    /** @var resource */
    private $file;
    private string|false $noColor;

    protected function setUp(): void
    {
        $this->file = tmpfile();
        $this->noColor = getenv('NO_COLOR');
        putenv('NO_COLOR');
    }

    protected function tearDown(): void
    {
        fclose($this->file);
        Colors::reset();
        putenv($this->noColor === false ? 'NO_COLOR' : "NO_COLOR={$this->noColor}");
    }

    public function testAlwaysAndNever(): void
    {
        Colors::setMode(ColorMode::Always);
        $this->assertTrue(Colors::isEnabledFor($this->file));
        Colors::setMode(ColorMode::Never);
        $this->assertFalse(Colors::isEnabledFor($this->file));
    }

    public function testAutoIsOffForAFile(): void
    {
        Colors::setMode(ColorMode::Auto);
        $this->assertFalse(Colors::isEnabledFor($this->file));
    }

    public function testAutoHonoursNoColor(): void
    {
        putenv('NO_COLOR=1');
        $this->assertSame(ColorMode::Auto, Colors::mode());
        $this->assertFalse(Colors::isEnabledFor($this->file));
    }

    public function testAlwaysWinsOverNoColor(): void
    {
        putenv('NO_COLOR=1');
        Colors::setMode(ColorMode::Always);
        $this->assertTrue(Colors::isEnabledFor($this->file));
    }

    public function testResetGoesBackToAuto(): void
    {
        Colors::setMode(ColorMode::Never);
        Colors::reset();
        $this->assertSame(ColorMode::Auto, Colors::mode());
    }
}
