<?php
namespace Tests\Cli;

use Ahc\Cli\Output\Writer;
use OSC\Cli\Reporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Reporter::class)]
class ReporterTest extends TestCase
{
    private string $file;
    private int $level = Reporter::DETAIL;
    private string|false $noColor;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'osc-reporter-');
        $this->noColor = getenv('NO_COLOR');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        putenv($this->noColor === false ? 'NO_COLOR' : "NO_COLOR={$this->noColor}");
    }

    private function reporter(): Reporter
    {
        return new Reporter(new Writer($this->file), fn(): int => $this->level);
    }

    private function written(): string
    {
        return (string) file_get_contents($this->file);
    }

    public static function tiers(): array
    {
        return [
            'debug' => ['debug', Reporter::DEBUG],
            'info' => ['info', Reporter::DETAIL],
            'note' => ['note', Reporter::OUTCOMES],
            'warn' => ['warn', Reporter::OUTCOMES],
            'ok' => ['ok', Reporter::OUTCOMES],
            'error' => ['error', Reporter::OUTCOMES],
        ];
    }

    #[DataProvider('tiers')]
    public function testEachMethodPrintsAtItsTierAndAbove(string $method, int $tier): void
    {
        $reporter = $this->reporter();
        $this->level = $tier - 1;
        $reporter->{$method}('hidden', true);
        $this->assertSame('', $this->written());

        $this->level = $tier;
        $reporter->{$method}('shown', true);
        $this->assertStringContainsString('shown', $this->written());
        $this->assertStringNotContainsString('hidden', $this->written());
    }

    public function testTheLevelIsReadWhenAMessageIsPrinted(): void
    {
        $this->level = Reporter::OUTCOMES;
        $reporter = $this->reporter();
        $reporter->info('a', true);
        $this->level = Reporter::DETAIL;
        $reporter->info('b', true);
        $this->assertStringNotContainsString('a', $this->written());
        $this->assertStringContainsString('b', $this->written());
    }

    public function testMessagesHideCredentials(): void
    {
        $this->level = Reporter::DEBUG;
        $reporter = $this->reporter();
        $url = 'https://user:secret@example.org/a.zip';
        foreach (['note', 'info', 'ok', 'warn', 'error', 'debug'] as $method) {
            $reporter->{$method}("{$method} {$url}", true);
        }
        $output = $this->written();
        $this->assertStringNotContainsString('secret', $output);
        $this->assertSame(6, substr_count($output, 'https://***@example.org/a.zip'));
    }

    public function testSectionPrintsTitleStatusAndDetail(): void
    {
        putenv('NO_COLOR=1');
        $this->reporter()->section('Modules', 'Installing 2 modules', 'nothing to do');
        $this->assertSame("\nModules — nothing to do\n  Installing 2 modules\n", $this->written());
    }

    public function testHeadingPrintsTitleAndRule(): void
    {
        putenv('NO_COLOR=1');
        $this->reporter()->heading('Phase 1/2');
        $this->assertSame("\nPhase 1/2\n─────────\n", $this->written());
    }

    public function testSectionAndHeadingAreSilentWhenQuiet(): void
    {
        $this->level = Reporter::QUIET;
        $reporter = $this->reporter();
        $reporter->section('Modules', 'detail', 'status');
        $reporter->heading('Phase 1/2');
        $this->assertSame('', $this->written());
    }

    public function testEndLineOnlyAtDetail(): void
    {
        $reporter = $this->reporter();
        $this->level = Reporter::OUTCOMES;
        $reporter->endLine();
        $this->assertSame('', $this->written());
        $this->level = Reporter::DETAIL;
        $reporter->endLine();
        $this->assertSame(PHP_EOL, $this->written());
    }

    public function testStderrWriterIsSharedPerProcess(): void
    {
        $this->assertSame(Reporter::stderrWriter(), Reporter::stderrWriter());
    }
}
