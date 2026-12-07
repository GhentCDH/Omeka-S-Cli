<?php
namespace Tests\Cli\Extension;

use OSC\Cli\Extension\ExtensionInput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExtensionInput::class)]
class ExtensionInputTest extends TestCase
{
    public function testDeclaredValuesAreReturned(): void
    {
        $input = new ExtensionInput(['file' => 'a.txt', 'force' => false], ['file', 'force']);
        $this->assertSame('a.txt', $input->value('file'));
        $this->assertFalse($input->value('force'));
        $this->assertSame(['file' => 'a.txt', 'force' => false], $input->values());
    }

    public function testAnUndeclaredNameNamesWhatIsDeclared(): void
    {
        $input = new ExtensionInput(['file' => 'a.txt'], ['file', 'force']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown argument or option 'fil'; this command declares: file, force.");
        $input->value('fil');
    }

    public function testWithNothingDeclaredTheErrorSaysNothing(): void
    {
        $input = new ExtensionInput([], []);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown argument or option 'file'; this command declares: nothing.");
        $input->value('file');
    }
}
