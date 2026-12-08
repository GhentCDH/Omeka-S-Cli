<?php
namespace OSC\Helper;

use OSC\Exceptions\OfflineException;

/**
 * Offline mode: the CLI does not contact the module/theme repositories (omeka.org, Daniel-KM) or the Omeka
 * version API on its own. Sources the user passes (release ZIPs, git, vocabularies, media) are still
 * fetched.
 *
 * Switched on by the Application from its global option --offline (or the OMEKA_S_CLI_OFFLINE environment
 * variable, its default): a process-wide policy, so services without a command (AddonResolver, Bundler,
 * CoreInstaller) can ask it. A child process gets --offline from the Application's global options.
 */
final class Offline
{
    public const ENV = 'OMEKA_S_CLI_OFFLINE';

    private static bool $isEnabled = false;

    public static function isEnabled(): bool
    {
        return self::$isEnabled;
    }

    /** Set by the Application from its global options; tests reset it with setEnabled(false). */
    public static function setEnabled(bool $isEnabled): void
    {
        self::$isEnabled = $isEnabled;
    }

    /**
     * @param string      $what        What the CLI would do, e.g. "search the module repositories"
     * @param string|null $alternative What the user can do instead, e.g. "pass a version number instead"
     * @throws OfflineException When offline mode is on
     */
    public static function assertOnline(string $what, ?string $alternative = null): void
    {
        if (!self::isEnabled()) {
            return;
        }
        $message = "Offline mode: cannot {$what}. ";
        $message .= $alternative
            ? ucfirst($alternative) . ', or drop --offline / unset ' . self::ENV . '.'
            : 'Drop --offline or unset ' . self::ENV . '.';
        throw new OfflineException($message);
    }
}
