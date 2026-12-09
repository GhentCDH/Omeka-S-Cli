<?php

namespace OSC\Database;

/**
 * A line of a dump, or a piece of one: a line longer than DumpFile::BLOCK comes in several pieces, so
 * memory stays bounded whatever the longest value. Only the first piece of a line starts it.
 */
final readonly class LinePiece
{
    /**
     * @param int    $line        The line's number, from 1
     * @param string $text        The text, with its newline if this piece ends the line
     * @param bool   $isLineStart Whether this piece starts its line
     */
    public function __construct(
        public int $line,
        public string $text,
        public bool $isLineStart
    ) {
    }
}
