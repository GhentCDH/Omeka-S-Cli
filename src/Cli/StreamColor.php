<?php

namespace OSC\Cli;

use Ahc\Cli\Output\Color;

/**
 * adhocore's colouriser for one stream: plain text unless Colors says the stream gets colour.
 *
 * adhocore's own Color colours every stream (also a file or a pipe) and only knows NO_COLOR; this one
 * decides per stream, and lets --color always win over NO_COLOR.
 */
class StreamColor extends Color
{
    /** @param resource $stream The stream the text is written to */
    public function __construct(private $stream)
    {
    }

    public function line(string $text, array $style = []): string
    {
        if (!Colors::isEnabledFor($this->stream)) {
            return $text;
        }

        // adhocore's line() without its NO_COLOR check: Colors has decided
        $style += ['bg' => null, 'fg' => static::WHITE, 'bold' => 0, 'mod' => null];
        $format = $style['bg'] === null ? str_replace(';:bg:', '', $this->format) : $this->format;

        return strtr($format, [
            ':mod:' => (int) ($style['mod'] ?? $style['bold']),
            ':fg:' => $style['fg'],
            ':bg:' => is_int($style['bg']) ? ($style['bg'] + 10) : $style['bg'],
            ':txt:' => $text,
        ]);
    }

    /** Style tags (`<bold>Usage</end>`, in help and tables): without colour, only the tags go. */
    public function colors(string $text): string
    {
        if (Colors::isEnabledFor($this->stream)) {
            return parent::colors($text);
        }

        $text = str_replace(['<eol>', '<eol/>', '</eol>', "\r\n", "\n"], PHP_EOL, $text);
        if (!preg_match_all('/<(\w+)>(.*?)<\/end>/s', $text, $matches)) {
            return $text;
        }
        $tags = array_map(fn (string $method) => "<{$method}>", array_unique($matches[1]));

        return str_replace([...$tags, '<end>', '</end>'], '', $text);
    }
}
