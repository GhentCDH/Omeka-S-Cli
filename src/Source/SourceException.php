<?php
namespace OSC\Source;

use InvalidArgumentException;

/**
 * A source written in a file that cannot be used. The reason is one of the error names of the shared
 * spec (fixtures/resolution/README.md), or INVALID for anything else (not a source at all, ...).
 */
final class SourceException extends InvalidArgumentException
{
    public const INVALID = 'invalid';
    /** A relative path leaves the root. */
    public const OUTSIDE_ROOT = 'outside-root';
    /** A git source or an http(s) repository URL has a `..` segment (also percent-encoded). */
    public const OUTSIDE_REPOSITORY = 'outside-repository';
    /** A segment of a relative path decodes to `/` or `\`. */
    public const ENCODED_SEPARATOR = 'encoded-separator';
    /**
     * A relative path has a `%` without two hex digits, escapes that are not UTF-8, a control
     * character (written or encoded), or an unencoded `#` or `?`.
     */
    public const INVALID_ENCODING = 'invalid-encoding';

    public function __construct(string $message, public readonly string $reason = self::INVALID)
    {
        parent::__construct($message);
    }
}
