<?php
namespace Tests\Spec;

use OSC\Addon\AddonReference;
use OSC\Addon\GitRef;
use OSC\Helper\Path;
use OSC\Helper\UrlCredentials;
use OSC\Source\Document;
use OSC\Source\DocumentSourceResolver;
use OSC\Source\GitFile;
use OSC\Source\GitHost\GitHubHost;
use OSC\Source\GitHost\GitLabHost;
use OSC\Source\GitHost\GitPathSegments;
use OSC\Source\GitRepository;
use OSC\Source\HttpUrl;
use OSC\Source\LocalPath;
use OSC\Source\Location;
use OSC\Source\SourceException;
use OSC\Source\SourceForm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The spec's resolution fixtures (fixtures/resolution/<case>/expected.json): every row resolved on its
 * own, against the file that declares it, once with the case read from disk and once from a URL (the
 * spec: "the results are the same whether the blueprint is read from disk or loaded from a URL").
 */
#[CoversClass(DocumentSourceResolver::class)]
#[CoversClass(SourceException::class)]
#[UsesClass(AddonReference::class)]
#[UsesClass(Document::class)]
#[UsesClass(GitFile::class)]
#[UsesClass(GitHubHost::class)]
#[UsesClass(GitLabHost::class)]
#[UsesClass(GitPathSegments::class)]
#[UsesClass(GitRef::class)]
#[UsesClass(GitRepository::class)]
#[UsesClass(HttpUrl::class)]
#[UsesClass(LocalPath::class)]
#[UsesClass(Location::class)]
#[UsesClass(Path::class)]
#[UsesClass(SourceForm::class)]
#[UsesClass(UrlCredentials::class)]
class ResolutionFixturesTest extends TestCase
{
    private const URL_BASE = 'https://example.org/fixtures/';

    /** @return array<string, array{string, array, string}> "<case> <in><pointer> (<from>)" => [case, row, from] */
    public static function rows(): array
    {
        $cases = [];
        foreach (glob(SpecFixtures::dir() . '/fixtures/resolution/*/expected.json') as $expected) {
            $case = basename(dirname($expected));
            foreach (json_decode(file_get_contents($expected), true, 512, JSON_THROW_ON_ERROR) as $row) {
                foreach (['disk', 'url'] as $from) {
                    $cases["{$case} {$row['in']}{$row['pointer']} ({$from})"] = [$case, $row, $from];
                }
            }
        }
        return $cases;
    }

    public function testEveryCaseIsThere(): void
    {
        // a changed layout of the spec repository must not leave the data provider silently empty
        $this->assertGreaterThanOrEqual(2 * 49, count(self::rows()));
    }

    #[DataProvider('rows')]
    public function testARowResolvesAsTheSpecSays(string $case, array $row, string $from): void
    {
        $caseDir = SpecFixtures::dir() . '/fixtures/resolution/' . $case;
        $document = $from === 'disk'
            ? new Document(LocalPath::fromAbsolute("{$caseDir}/{$row['in']}"), $caseDir)
            : new Document(HttpUrl::fromUrl(self::URL_BASE . "{$case}/{$row['in']}"), self::URL_BASE . "{$case}/");
        $data = json_decode(file_get_contents("{$caseDir}/{$row['in']}"), true, 512, JSON_THROW_ON_ERROR);
        $segments = array_slice(explode('/', $row['pointer']), 1);
        $raw = self::at($data, $segments);
        $entry = self::at($data, array_slice($segments, 0, -1));
        $expected = $row['resolved'];

        try {
            $actual = self::isAddonSource($row['in'], $segments)
                ? self::addon($raw, $entry, $document)
                : self::describe(DocumentSourceResolver::file($raw, $document));
        } catch (SourceException $e) {
            $this->assertSame($expected, ['error' => $e->reason], $e->getMessage());
            return;
        }
        $this->assertSame(self::expected($expected, $caseDir, $case, $from), $actual);
    }

    /** A module or theme `source`: in the blueprint's modules/themes, or in a file imported there. */
    private static function isAddonSource(string $in, array $segments): bool
    {
        $list = $in === 'blueprint.json' ? $segments[0] : basename($in, '.json');
        return in_array($list, ['modules', 'themes'], true) && end($segments) === 'source';
    }

    private static function addon(string $raw, array $entry, Document $document): array
    {
        $source = DocumentSourceResolver::addon($raw, $document);
        $reference = AddonReference::fromBlueprint($entry['name'], $source, $entry['version'] ?? null);
        if ($reference->source instanceof GitRepository) {
            return self::repository($reference->source);
        }
        return self::describe($reference->source);
    }

    /** A resolved Location in the shape of the spec's `resolved`, before it is matched to a case. */
    private static function describe(Location $location): array
    {
        return $location->isRemote() ? ['url' => $location->value()] : ['path' => $location->value()];
    }

    /** `{ repository: "<host>/<path>", ref }`, from the clone URL. */
    private static function repository(GitRepository $repository): array
    {
        $cloneUrl = $repository->cloneUrl();
        if (preg_match('#\Agit@([^:]+):(.+)\z#', $cloneUrl, $m) === 1) {
            $where = "{$m[1]}/{$m[2]}";
        } else {
            $where = preg_replace('#\A[a-z]+://#i', '', $cloneUrl);
        }
        return ['repository' => preg_replace('#\.git\z#', '', rtrim($where, '/')), 'ref' => $repository->ref()];
    }

    /**
     * The spec's `resolved` in the CLI's terms: a `path` is a file under the case folder (decoded), or
     * from a URL the encoded URL; a file in a repository is the host's raw URL (`HEAD` without a ref).
     */
    private static function expected(array $resolved, string $caseDir, string $case, string $from): array
    {
        if (isset($resolved['path']) && !isset($resolved['repository'])) {
            return $from === 'disk'
                ? ['path' => "{$caseDir}/{$resolved['path']}"]
                : ['url' => self::URL_BASE . "{$case}/" . implode('/', array_map('rawurlencode', explode('/', $resolved['path'])))];
        }
        if (isset($resolved['repository'], $resolved['path'])) {
            [$host, $repository] = explode('/', $resolved['repository'], 2);
            $ref = $resolved['ref'] ?? 'HEAD';
            $url = $host === 'github.com'
                ? "https://raw.githubusercontent.com/{$repository}/{$ref}/{$resolved['path']}"
                : "https://{$host}/{$repository}/-/raw/{$ref}/{$resolved['path']}";
            return ['url' => $url];
        }
        return $resolved;
    }

    private static function at(mixed $data, array $segments): mixed
    {
        foreach ($segments as $segment) {
            $data = $data[str_replace(['~1', '~0'], ['/', '~'], $segment)];
        }
        return $data;
    }
}
