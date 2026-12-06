<?php

namespace OSC\Cli;

use InvalidArgumentException;

/** When to use colours (--color). */
enum ColorMode: string
{
    /** When writing to a terminal, unless NO_COLOR is set. */
    case Auto = 'auto';
    case Always = 'always';
    case Never = 'never';

    /**
     * The mode the --color option in a command line names (the last one wins), read before the command
     * line is parsed: adhocore runs --help as soon as it meets it, so a later --color would not count.
     *
     * @param string[] $argv
     * @return self|null Null without --color, or for an invalid or missing value (the parser refuses it)
     */
    public static function fromArgv(array $argv): ?self
    {
        $value = null;
        foreach (array_values($argv) as $i => $arg) {
            if ($arg === '--color') {
                $value = $argv[$i + 1] ?? '';
            } elseif (str_starts_with($arg, '--color=')) {
                $value = substr($arg, strlen('--color='));
            }
        }
        return $value === null ? null : self::tryFrom($value);
    }

    /**
     * The mode a --color value names.
     *
     * @throws InvalidArgumentException For any other value
     */
    public static function fromOption(?string $value): self
    {
        return self::tryFrom((string) $value)
            ?? throw new InvalidArgumentException("Invalid --color value '{$value}': use auto, always or never.");
    }
}
