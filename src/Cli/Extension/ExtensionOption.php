<?php

namespace OSC\Cli\Extension;

use Ahc\Cli\Input\Option;

/**
 * An extension command's option, built from its flags only ('-l --level'). Unlike adhocore's Option,
 * 'no-' and 'with-' are plain words: '--no-cache' is the switch noCache, true when given (adhocore
 * would name it cache, invert it, and strip 'no-' even inside a word: '--know-how' → kow-how).
 */
final class ExtensionOption extends Option
{
    protected function parse(string $raw): void
    {
        $flags = preg_split('/[\s,|]+/', trim($raw));
        $this->short = $this->long = $flags[0];
        if (isset($flags[1])) {
            $this->long = $flags[1];
        }
        $this->name = ltrim($this->long, '-');
    }

    public function bool(): bool
    {
        return false;
    }
}
