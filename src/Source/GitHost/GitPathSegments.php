<?php
namespace OSC\Source\GitHost;

use OSC\Addon\GitRef;
use OSC\Source\SourceException;

/**
 * Keeps a file reference inside its git repository: the owner, repository, namespace and path
 * segments may not be empty, `.` or `..` (also percent-encoded, `%2e%2e`), nor decode to a `/` or `\`,
 * so the raw URL built from them cannot normalize into another git repository.
 */
final class GitPathSegments
{
    /**
     * @param string $part      What the segments are, for the message (e.g. "path")
     * @param string $segments  A `/`-separated value
     * @param string $reference The whole reference, for the message
     * @throws SourceException OUTSIDE_REPOSITORY for a `..` segment, INVALID for another bad segment
     */
    public static function assertInside(string $part, string $segments, string $reference): void
    {
        foreach (explode('/', $segments) as $segment) {
            $decoded = rawurldecode($segment);
            if ($decoded === '' || $decoded === '.' || $decoded === '..' || strpbrk($decoded, '/\\') !== false) {
                throw new SourceException(
                    "Reference '{$reference}' leaves its git repository: the {$part} may not contain empty, '.' or '..' segments.",
                    $decoded === '..' ? SourceException::OUTSIDE_REPOSITORY : SourceException::INVALID
                );
            }
        }
    }

    /**
     * A ref as written and as decoded must both be valid git refs, so `%2e%2e` cannot become `..` on
     * the server.
     *
     * @throws SourceException When $ref is not a valid git ref: OUTSIDE_REPOSITORY when it has a `..`
     *                         segment, as written or decoded
     */
    public static function assertRef(string $ref, string $reference): void
    {
        $decoded = rawurldecode($ref);
        if (in_array('..', explode('/', $decoded), true)) {
            throw new SourceException(
                "Reference '{$reference}' leaves its git repository: the ref may not contain '..' segments.",
                SourceException::OUTSIDE_REPOSITORY
            );
        }
        if (!GitRef::isValid($ref) || !GitRef::isValid($decoded)) {
            throw new SourceException("Reference '{$reference}' has an invalid git ref '{$ref}'.");
        }
    }
}
