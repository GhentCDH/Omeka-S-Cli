<?php
namespace Tests\Cli;

use Ahc\Cli\Output\Color;
use Ahc\Cli\Output\Writer;
use OSC\Cli\ColorMode;
use OSC\Cli\Colors;
use OSC\Cli\Reporter;
use OSC\Cli\StreamColor;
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
        Colors::reset();
        putenv($this->noColor === false ? 'NO_COLOR' : "NO_COLOR={$this->noColor}");
    }

    private function reporter(): Reporter
    {
        return new Reporter(new Writer($this->file), fn(): int => $this->level);
    }

    /** A reporter whose writer colours (Always), and adhocore's Color to build the expected strings. */
    private function colouredReporter(): array
    {
        putenv('NO_COLOR');
        Colors::setMode(ColorMode::Always);
        $handle = fopen($this->file, 'a');
        return [new Reporter(new Writer($this->file, new StreamColor($handle)), fn(): int => $this->level), new Color()];
    }

    private function written(): string
    {
        return (string) file_get_contents($this->file);
    }

    public function testDebugIsNotShownAtVerbose(): void
    {
        $this->level = Reporter::VERBOSE;
        $reporter = $this->reporter();
        $reporter->info('detail');
        $reporter->debug('trace');
        $this->assertStringContainsString('detail', $this->written());
        $this->assertStringNotContainsString('trace', $this->written());
    }

    public function testANestedSubCommandsDetailNeedsVerbose(): void
    {
        $reporter = new Reporter(new Writer($this->file), fn (): int => $this->level, isNested: true);
        $this->level = Reporter::DETAIL;
        $reporter->note('n');
        $reporter->success('s');
        $reporter->warning('w');
        $reporter->section('S');
        $reporter->info('hidden detail');
        $this->assertStringNotContainsString('hidden detail', $this->written());
        foreach (['n', 's', 'w', 'S'] as $text) {
            $this->assertStringContainsString($text, $this->written());
        }

        $this->level = Reporter::VERBOSE;
        $reporter->info('shown detail');
        $reporter->debug('trace');
        $this->assertStringContainsString('shown detail', $this->written());
        $this->assertStringNotContainsString('trace', $this->written());

        $this->level = Reporter::DEBUG;
        $reporter->debug('trace');
        $this->assertStringContainsString('trace', $this->written());
    }

    public static function tiers(): array
    {
        return [
            'debug' => ['debug', Reporter::DEBUG],
            'info' => ['info', Reporter::DETAIL],
            'note' => ['note', Reporter::OUTCOMES],
            'warning' => ['warning', Reporter::OUTCOMES],
            'success' => ['success', Reporter::OUTCOMES],
            'error' => ['error', Reporter::QUIET],
        ];
    }

    #[DataProvider('tiers')]
    public function testEachMethodPrintsAtItsTierAndAbove(string $method, int $tier): void
    {
        $reporter = $this->reporter();
        if ($tier > Reporter::QUIET) {
            $this->level = $tier - 1;
            $reporter->{$method}('hidden');
            $this->assertSame('', $this->written());
        }

        $this->level = $tier;
        $reporter->{$method}('shown');
        $this->assertStringContainsString('shown', $this->written());
        $this->assertStringNotContainsString('hidden', $this->written());
    }

    public function testTheLevelIsReadWhenAMessageIsPrinted(): void
    {
        $this->level = Reporter::OUTCOMES;
        $reporter = $this->reporter();
        $reporter->info('a');
        $this->level = Reporter::DETAIL;
        $reporter->info('b');
        $this->assertStringNotContainsString('a', $this->written());
        $this->assertStringContainsString('b', $this->written());
    }

    public function testMessagesHideCredentials(): void
    {
        $this->level = Reporter::DEBUG;
        $reporter = $this->reporter();
        $url = 'https://user:secret@example.org/a.zip';
        foreach (['note', 'info', 'success', 'warning', 'error', 'debug'] as $method) {
            $reporter->{$method}("{$method} {$url}");
        }
        $output = $this->written();
        $this->assertStringNotContainsString('secret', $output);
        $this->assertSame(6, substr_count($output, 'https://***@example.org/a.zip'));
    }

    public function testEveryMessageIsALine(): void
    {
        putenv('NO_COLOR=1');
        $this->level = Reporter::DEBUG;
        foreach (['note', 'success', 'warning', 'error', 'info', 'debug'] as $method) {
            @unlink($this->file);
            $reporter = $this->reporter();
            $reporter->{$method}('a');
            $reporter->{$method}('b');
            $this->assertSame('a' . PHP_EOL . 'b' . PHP_EOL, $this->written(), $method);
        }
    }

    public function testAStepPrintsDoneAndReturnsTheResult(): void
    {
        putenv('NO_COLOR=1');
        $result = $this->reporter()->info('Download x', work: fn () => 42);
        $this->assertSame(42, $result);
        $this->assertSame('Download x ... done' . PHP_EOL, $this->written());
    }

    public function testTheDoneTextCanBeChosen(): void
    {
        putenv('NO_COLOR=1');
        $reporter = $this->reporter();
        $reporter->info('Stage', work: fn () => null, done: 'done in /tmp/s');
        $reporter->info('Count', work: fn () => 3, done: fn (int $n) => "found {$n}");
        $this->assertSame('Stage ... done in /tmp/s' . PHP_EOL . 'Count ... found 3' . PHP_EOL, $this->written());
    }

    public function testAFailedStepSaysSoAndPassesTheErrorOn(): void
    {
        putenv('NO_COLOR=1');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('boom');
            $this->reporter()->info('Download x', work: fn () => throw new \RuntimeException('boom'));
        } finally {
            $this->assertSame('Download x ... failed' . PHP_EOL, $this->written());
        }
    }

    public function testAHiddenStepStillRuns(): void
    {
        $this->level = Reporter::OUTCOMES;
        $this->assertSame('r', $this->reporter()->info('x', work: fn () => 'r'));
        $this->level = Reporter::DETAIL;
        $this->assertSame('d', $this->reporter()->debug('x', work: fn () => 'd'));
        $this->assertSame('', $this->written());
    }

    public function testADebugStepIsShownWithDebug(): void
    {
        putenv('NO_COLOR=1');
        $this->level = Reporter::DEBUG;
        $this->reporter()->debug('Move', work: fn () => null);
        $this->assertSame('Move ... done' . PHP_EOL, $this->written());
    }

    public function testAStepHidesCredentials(): void
    {
        putenv('NO_COLOR=1');
        $this->reporter()->info(
            'Download https://u:secret@example.org/a.zip',
            work: fn () => null,
            done: 'done: https://u:secret@example.org'
        );
        $this->assertStringNotContainsString('secret', $this->written());
        $this->assertStringContainsString('https://***@example.org/a.zip', $this->written());
    }

    public function testErrorsPrintUnderQuiet(): void
    {
        putenv('NO_COLOR=1');
        $this->level = Reporter::QUIET;
        $reporter = $this->reporter();
        $reporter->error('bad');
        $reporter->warning('w');
        $reporter->note('n');
        $this->assertSame('bad' . PHP_EOL, $this->written());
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

    public function testStatusHasColourAndTheRestIsPlain(): void
    {
        $this->level = Reporter::DEBUG;
        $c = new Color();
        $expected = [
            'info' => 'a' . PHP_EOL,
            'note' => 'a' . PHP_EOL,
            'success' => $c->ok('a') . PHP_EOL,
            'warning' => $c->warn('a') . PHP_EOL,
            'error' => $c->error('a') . PHP_EOL,
            'debug' => $c->line('a', ['fg' => 39, 'mod' => 2]) . PHP_EOL,
        ];
        foreach ($expected as $method => $line) {
            [$reporter] = $this->colouredReporter();
            $reporter->{$method}('a');
            $this->assertSame($line, $this->written(), $method);
        }
    }

    public function testAStepColoursItsResult(): void
    {
        [$reporter, $c] = $this->colouredReporter();
        $reporter->info('Download x', work: fn () => 1);
        $this->assertSame('Download x ... ' . $c->ok('done') . PHP_EOL, $this->written());

        [$reporter] = $this->colouredReporter();
        try {
            $reporter->info('Download x', work: fn () => throw new \RuntimeException('boom'));
        } catch (\RuntimeException) {
        }
        $this->assertSame('Download x ... ' . $c->error('failed') . PHP_EOL, $this->written());
    }

    public function testTheSectionTitleStaysCyan(): void
    {
        [$reporter, $c] = $this->colouredReporter();
        $reporter->section('Modules', 'detail');
        $this->assertStringContainsString($c->boldCyan('Modules'), $this->written());
        $this->assertStringContainsString($c->line('  detail', ['fg' => 39, 'mod' => 2]), $this->written());
    }

    public function testStderrWriterIsSharedPerProcess(): void
    {
        $this->assertSame(Reporter::stderrWriter(), Reporter::stderrWriter());
    }
}
