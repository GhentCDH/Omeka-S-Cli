<?php

namespace OSC\Cli;

/**
 * Whether output gets colour, for the whole process (--color, like OSC\Helper\Offline).
 *
 * Auto, the default, colours a stream only when it is a terminal and NO_COLOR is unset or empty
 * (https://no-color.org); Always and Never decide for every stream, NO_COLOR included.
 */
final class Colors
{
    private static ColorMode $mode = ColorMode::Auto;

    public static function setMode(ColorMode $mode): void
    {
        self::$mode = $mode;
    }

    public static function mode(): ColorMode
    {
        return self::$mode;
    }

    /**
     * Whether text written to $stream gets colour.
     *
     * @param resource $stream
     */
    public static function isEnabledFor($stream): bool
    {
        return match (self::$mode) {
            ColorMode::Always => true,
            ColorMode::Never => false,
            ColorMode::Auto => (string) getenv('NO_COLOR') === '' && @stream_isatty($stream),
        };
    }

    /** Back to Auto (tests). */
    public static function reset(): void
    {
        self::$mode = ColorMode::Auto;
    }
}
