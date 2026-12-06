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
