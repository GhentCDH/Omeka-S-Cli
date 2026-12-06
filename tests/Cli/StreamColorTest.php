<?php
namespace Tests\Cli;

use Ahc\Cli\Output\Color;
use OSC\Cli\ColorMode;
use OSC\Cli\Colors;
use OSC\Cli\StreamColor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(StreamColor::class)]
class StreamColorTest extends TestCase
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

    public function testPlainWhenOff(): void
    {
        Colors::setMode(ColorMode::Never);
        $this->assertSame('x', (new StreamColor($this->file))->ok('x'));
    }

    public function testColouredWhenOn(): void
    {
        Colors::setMode(ColorMode::Always);
        $this->assertSame((new Color())->ok('x'), (new StreamColor($this->file))->ok('x'));
    }

    public function testAlwaysColoursDespiteNoColor(): void
    {
        $expected = (new Color())->ok('x');
        putenv('NO_COLOR=1');
        Colors::setMode(ColorMode::Always);
        $this->assertSame($expected, (new StreamColor($this->file))->ok('x'));
    }

    public function testTagsAreStrippedWhenOff(): void
    {
        Colors::setMode(ColorMode::Never);
        $this->assertSame(
            'Usage: x' . PHP_EOL . 'more',
            (new StreamColor($this->file))->colors('<bold>Usage:</end> <comment>x</end><eol>more')
        );
    }

    public function testTagsAreColouredWhenOn(): void
    {
        Colors::setMode(ColorMode::Always);
        $text = '<bold>Usage:</end> <comment>x</end><eol>more';
        $this->assertSame((new Color())->colors($text), (new StreamColor($this->file))->colors($text));
    }
}
