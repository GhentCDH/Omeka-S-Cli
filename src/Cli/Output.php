<?php

namespace OSC\Cli;

use Ahc\Cli\Output\Table;
use Ahc\Cli\Output\Writer;
use OSC\Extension\OutputFormat;

/**
 * Data output on stdout: a command's result, in the format the user chose (-j/-t/-c), never silenced
 * by -q. Messages go through the Reporter instead.
 *
 * render() returns the text formatted() prints, so a document that is printed or written to a file is
 * the same bytes either way.
 */
final class Output implements \OSC\Extension\Output
{
    /** One JSON style for all output: readable URLs and text, and an error for what can't be encoded. */
    public const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * @param Writer   $writer       Where data goes (stdout)
     * @param \Closure $chosenFormat Closure(): ?OutputFormat, the format the user chose, read on each call
     */
    public function __construct(
        private readonly Writer $writer,
        private readonly \Closure $chosenFormat,
    ) {
    }

    public function format(OutputFormat $default): OutputFormat
    {
        return ($this->chosenFormat)() ?? $default;
    }

    public function formatted(mixed $data, OutputFormat $default = OutputFormat::Json): void
    {
        $this->raw($this->render($data, $this->format($default)));
    }

    public function raw(string $text): void
    {
        $this->writer->raw($text);
    }

    /**
     * The text formatted() prints for $data in $format: it ends in a newline, and is empty for an empty
     * table or CSV. Table and CSV take a list of rows (arrays); other data is rendered as JSON.
     *
     * @throws \JsonException For data JSON can't encode (e.g. invalid UTF-8)
     */
    public function render(mixed $data, OutputFormat $format): string
    {
        if ($format === OutputFormat::Json || !self::isRows($data)) {
            return json_encode($data, JSON_PRETTY_PRINT | self::JSON_FLAGS) . "\n";
        }
        if ($data === []) {
            return '';
        }
        $rows = self::readable($data);

        return $format === OutputFormat::Table ? (new Table())->render($rows) : self::csv($rows);
    }

    /** A list whose items are all arrays (the empty list included). */
    private static function isRows(mixed $data): bool
    {
        return is_array($data) && array_is_list($data)
            && array_reduce($data, fn (bool $isRow, mixed $row) => $isRow && is_array($row), true);
    }

    /** Values a table or CSV can show: booleans as yes/no, null as unknown (recursively). */
    private static function readable(mixed $value): mixed
    {
        return match (true) {
            is_array($value) => array_map([self::class, 'readable'], $value),
            is_bool($value) => $value ? 'yes' : 'no',
            $value === null => 'unknown',
            default => $value,
        };
    }

    /** A header row of the first row's keys, then the rows, as fputcsv() writes them. */
    private static function csv(array $rows): string
    {
        $handle = fopen('php://temp', 'w+');
        fputcsv($handle, array_keys($rows[0]));
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
