<?php
namespace Tests\Cli\Extension;

use Ahc\Cli\Output\Writer;
use OSC\Cli\Colors;
use OSC\Cli\Extension\ExtensionReporter;
use OSC\Cli\Reporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExtensionReporter::class)]
class ExtensionReporterTest extends TestCase
{
    private string $file;
    private string|false $noColor;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'osc-ext-reporter-');
        $this->noColor = getenv('NO_COLOR');
        putenv('NO_COLOR=1');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        Colors::reset();
        putenv($this->noColor === false ? 'NO_COLOR' : "NO_COLOR={$this->noColor}");
    }

    private function reporter(): ExtensionReporter
    {
        return new ExtensionReporter(new Reporter(new Writer($this->file), fn (): int => Reporter::DEBUG));
    }

    public static function methods(): array
    {
        return [['note'], ['info'], ['success'], ['warning'], ['error'], ['debug']];
    }

    #[DataProvider('methods')]
    public function testEachMessageReachesTheReporter(string $method): void
    {
        $this->reporter()->$method("a {$method} message");
        $this->assertStringContainsString("a {$method} message\n", (string) file_get_contents($this->file));
    }

    public function testASectionWritesItsTitleDetailAndStatus(): void
    {
        $this->reporter()->section('Modules', 'CodeSnippets', 'installed');
        $written = (string) file_get_contents($this->file);
        foreach (['Modules', 'CodeSnippets', 'installed'] as $text) {
            $this->assertStringContainsString($text, $written);
        }
    }
}
