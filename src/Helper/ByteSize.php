<?php

namespace OSC\Helper;

/**
 * A number of bytes for people: '512 B', '1.5 KB', '12.3 MB', '1.25 GB' (powers of 1024).
 */
final class ByteSize
{
    /** unit => decimals shown */
    private const UNITS = ['B' => 0, 'KB' => 1, 'MB' => 1, 'GB' => 2, 'TB' => 2];

    public static function format(int $bytes): string
    {
        $size = (float) $bytes;
        foreach (self::UNITS as $unit => $decimals) {
            if ($size < 1024 || $unit === array_key_last(self::UNITS)) {
                $number = number_format($size, $decimals, '.', '');
                // '1.50' reads as '1.5', '512.0' as '512'
                $number = $decimals > 0 ? rtrim(rtrim($number, '0'), '.') : $number;
                return "{$number} {$unit}";
            }
            $size /= 1024;
        }
        throw new \LogicException('unreachable');
    }
}
