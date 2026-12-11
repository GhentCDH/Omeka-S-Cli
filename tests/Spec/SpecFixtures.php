<?php
namespace Tests\Spec;

use OSC\Helper\ResourceFetcher;
use OSC\Source\HttpUrl;
use PharData;
use RuntimeException;

/**
 * The blueprint spec at the release the CLI pins (its fixtures, schema and tests), downloaded once into
 * tests/fixtures/spec/<REF>/ (gitignored), like the schema. No network after the first run.
 */
final class SpecFixtures
{
    /** The spec release whose fixtures the tests run: the one BlueprintValidator::SCHEMA_SOURCE pins. */
    public const REF = 'v0.2.0';

    private const TARBALL = 'https://codeload.github.com/omeka-s-contrib/omeka-s-blueprints/tar.gz/';

    /** The extracted spec root (holding fixtures/, assets/schema/ and tests/), downloaded on first use. */
    public static function dir(): string
    {
        self::fetch();
        return self::target();
    }

    /** Download and extract the spec release when it is not there yet. */
    public static function fetch(): void
    {
        $target = self::target();
        if (is_dir($target . '/fixtures')) {
            return;
        }
        $work = dirname($target) . '/.download-' . bin2hex(random_bytes(4));
        if (!mkdir($work, 0775, true)) {
            throw new RuntimeException("Could not create {$work}");
        }
        try {
            $tarball = $work . '/spec.tar.gz';
            file_put_contents($tarball, ResourceFetcher::fetch(HttpUrl::fromUrl(self::TARBALL . self::REF)));
            (new PharData($tarball))->extractTo($work . '/extracted');
            $roots = glob($work . '/extracted/*', GLOB_ONLYDIR);
            if (count($roots) !== 1) {
                throw new RuntimeException('Unexpected layout of the spec tarball ' . self::REF);
            }
            if (is_dir($target)) {
                self::remove($target);
            }
            rename($roots[0], $target);
        } finally {
            self::remove($work);
        }
    }

    private static function target(): string
    {
        return dirname(__DIR__) . '/fixtures/spec/' . self::REF;
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::remove($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
