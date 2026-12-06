<?php
namespace Tests\Cli;

use Ahc\Cli\Output\Writer;
use OSC\Cli\Output;
use OSC\Extension\OutputFormat;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Output::class)]
class OutputTest extends TestCase
{
    private string $file;
    private string|false $noColor;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'osc-output-');
        $this->noColor = getenv('NO_COLOR');
        putenv('NO_COLOR=1');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        putenv($this->noColor === false ? 'NO_COLOR' : "NO_COLOR={$this->noColor}");
    }

    private function newOutput(?OutputFormat $chosen = null): Output
    {
        return new Output(new Writer($this->file), fn (): ?OutputFormat => $chosen);
    }

    private function written(): string
    {
        return (string) file_get_contents($this->file);
    }

    public function testJsonIsPrettyPrinted(): void
    {
        $this->newOutput()->formatted(['a' => 1, 'u' => 'x/y', 'n' => 'Palantíri']);
        $this->assertSame("{\n    \"a\": 1,\n    \"u\": \"x/y\",\n    \"n\": \"Palantíri\"\n}\n", $this->written());
    }

    public static function formats(): array
    {
        return ['json' => [OutputFormat::Json], 'table' => [OutputFormat::Table], 'csv' => [OutputFormat::Csv]];
    }

    #[DataProvider('formats')]
    public function testRenderReturnsWhatFormattedPrints(OutputFormat $format): void
    {
        $rows = [['id' => 1, 'name' => 'A, B', 'active' => true]];
        $output = $this->newOutput();
        $output->formatted($rows, $format);
        $this->assertSame($this->written(), $output->render($rows, $format));
    }

    public function testInvalidUtf8IsAnError(): void
    {
        $this->expectException(\JsonException::class);
        $this->newOutput()->render(["\xB1"], OutputFormat::Json);
    }

    public function testTheChosenFormatWinsOverTheDefault(): void
    {
        $this->newOutput(OutputFormat::Csv)->formatted([['id' => 1]], OutputFormat::Table);
        $this->assertSame("id\n1\n", $this->written());
    }

    public function testFormatFallsBackToTheDefault(): void
    {
        $this->assertSame(OutputFormat::Table, $this->newOutput()->format(OutputFormat::Table));
        $this->assertSame(OutputFormat::Csv, $this->newOutput(OutputFormat::Csv)->format(OutputFormat::Table));
    }

    public function testTableShowsBooleansAndNulls(): void
    {
        $this->newOutput()->formatted([['id' => 1, 'active' => true, 'x' => null]], OutputFormat::Table);
        foreach (['Id', 'yes', 'unknown'] as $text) {
            $this->assertStringContainsString($text, $this->written());
        }
    }

    public function testCsvQuotesLikeFputcsv(): void
    {
        $this->newOutput()->formatted([['id' => 1, 'name' => 'A, B']], OutputFormat::Csv);
        $this->assertSame("id,name\n1,\"A, B\"\n", $this->written());
    }

    public static function rowFormats(): array
    {
        return ['table' => [OutputFormat::Table], 'csv' => [OutputFormat::Csv]];
    }

    #[DataProvider('rowFormats')]
    public function testAnEmptyListPrintsNothingAsTableOrCsv(OutputFormat $format): void
    {
        $this->newOutput()->formatted([], $format);
        $this->assertSame('', $this->written());
    }

    public function testAnEmptyListIsAnEmptyJsonArray(): void
    {
        $this->newOutput()->formatted([]);
        $this->assertSame("[]\n", $this->written());
    }

    public function testDataThatIsNotRowsIsPrintedAsJson(): void
    {
        $output = $this->newOutput();
        $this->assertSame("\"text\"\n", $output->render('text', OutputFormat::Table));
        $this->assertSame("{\n    \"a\": 1\n}\n", $output->render(['a' => 1], OutputFormat::Csv));
    }

    public function testRawIsWrittenAsIs(): void
    {
        $this->newOutput()->raw("a\\/b\n");
        $this->assertSame("a\\/b\n", $this->written());
    }
}
