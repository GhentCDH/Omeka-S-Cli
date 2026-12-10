<?php
namespace Tests\Helper;

use OSC\Helper\ByteSize;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ByteSize::class)]
class ByteSizeTest extends TestCase
{
    public function testSizesAreShownInTheLargestFittingUnit(): void
    {
        $this->assertSame('512 B', ByteSize::format(512));
        $this->assertSame('1.5 KB', ByteSize::format(1536));
        $this->assertSame('12.3 MB', ByteSize::format((int) (12.3 * 1048576)));
        $this->assertSame('1.25 GB', ByteSize::format((int) (1.25 * 1073741824)));
    }
}
