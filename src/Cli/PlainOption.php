<?php

namespace OSC\Cli;

use Ahc\Cli\Input\Option;

/**
 * An option adhocore takes as written, built from its flags only ('-l --level'): an extension command's
 * option, and a global option as help shows it. Unlike adhocore's Option, 'no-' and 'with-' are plain
 * words: '--no-cache' is the switch noCache, true when given (adhocore would name it cache, invert it,
 * and strip 'no-' even inside a word: '--know-how' → kow-how).
 *
 * A value option of an extension is registered without its default (adhocore's value is null when the
 * option is not given); shownDefault() puts the declared one back in --help.
 */
final class PlainOption extends Option
{
    private mixed $shownDefault = null;

    public function shownDefault(mixed $default): static
    {
        $this->shownDefault = $default;
        return $this;
    }

    public function desc(bool $withDefault = false): string
    {
        if (!$withDefault || $this->shownDefault === null || $this->shownDefault === '') {
            return parent::desc($withDefault);
        }
        return ltrim(sprintf('%s [default: %s]', $this->desc, json_encode($this->shownDefault)));
    }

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
