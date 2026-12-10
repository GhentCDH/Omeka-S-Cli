<?php
namespace Tests\Omeka;

use Exception;
use OSC\Cli\Reporter;
use OSC\Exceptions\OmekaNeedsMigrationException;
use OSC\Exceptions\OmekaNotInstalledException;
use OSC\Helper\OmekaVersion;
use OSC\Helper\Path;
use OSC\Omeka\OmekaContext;
use OSC\Omeka\OmekaInstance;
use OSC\Omeka\OmekaInstanceFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeOmekaInstance;
use Tests\Support\FakeOmekaInstanceFactory;

#[CoversClass(OmekaContext::class)]
#[UsesClass(OmekaVersion::class)]
#[UsesClass(Path::class)]
#[UsesClass(OmekaNotInstalledException::class)]
#[UsesClass(OmekaNeedsMigrationException::class)]
#[UsesClass(OmekaInstance::class)]
#[UsesClass(OmekaInstanceFactory::class)]
class OmekaContextTest extends TestCase
{
    use FakeOmekaDir;
    use FakeOmekaInstance;

    protected function tearDown(): void
    {
        $this->removeFakeOmekaDirs();
    }

    public function testFindsTheInstallationFromASubdirectory(): void
    {
        $root = $this->fakeOmekaDir();
        $context = new OmekaContext(null, $root . '/modules', new OmekaInstanceFactory());
        $this->assertSame($root, $context->findPath());
        $this->assertSame($root, $context->path());
    }

    public function testNothingFoundOutsideAnInstallation(): void
    {
        $context = new OmekaContext(null, $this->emptyTempDir(), new OmekaInstanceFactory());
        $this->assertNull($context->findPath());
        $this->assertFalse($context->isAvailable());
        $this->expectExceptionMessage('Could not find a valid Omeka S context.');
        $context->path();
    }

    public function testAMissingBasePathThrows(): void
    {
        $context = new OmekaContext($this->emptyTempDir() . '/nope', '/', new OmekaInstanceFactory());
        $this->expectExceptionMessage('The provided base path does not exist.');
        $context->findPath();
    }

    public function testABasePathThatIsNoInstallationThrows(): void
    {
        $dir = $this->emptyTempDir();
        $context = new OmekaContext($dir, '/', new OmekaInstanceFactory());
        $this->expectExceptionMessage("The provided base path {$dir} does not contain a valid Omeka S context.");
        $context->findPath();
    }

    public function testARelativeBasePathIsResolvedFromTheWorkingDirectory(): void
    {
        $root = $this->fakeOmekaDir();
        $context = new OmekaContext('./omeka', dirname($root), new OmekaInstanceFactory());
        $this->assertSame($root, $context->path());
    }

    public function testTheInstanceIsThePublicOmeka(): void
    {
        $this->assertTrue(is_subclass_of(\OSC\Omeka\OmekaInstance::class, \OSC\Extension\Omeka::class));
    }

    public function testThePathIsReportedOnce(): void
    {
        $root = $this->fakeOmekaDir();
        $reporter = $this->createMock(Reporter::class);
        $reporter->expects($this->once())->method('debug')->with("Omeka S found at {$root}");
        $context = new OmekaContext(null, $root, new OmekaInstanceFactory(), $reporter);
        $context->path();
        $context->path();
    }

    public function testTheVersionIsReadFromTheFiles(): void
    {
        $context = new OmekaContext(null, $this->fakeOmekaDir(), new OmekaInstanceFactory());
        $this->assertSame('4.2.1', $context->version());
    }

    public static function omekaEntries(): array
    {
        return [
            'bootstrap.php' => ['bootstrap.php'],
            'application.config.php' => ['application/config/application.config.php'],
            'modules' => ['modules'],
            'themes' => ['themes'],
            'files' => ['files'],
        ];
    }

    #[DataProvider('omekaEntries')]
    public function testIsOmekaDirNeedsAllFiveEntries(string $entry): void
    {
        $root = $this->fakeOmekaDir();
        $this->assertTrue(OmekaContext::isOmekaDir($root));
        is_dir("{$root}/{$entry}") ? rmdir("{$root}/{$entry}") : unlink("{$root}/{$entry}");
        $this->assertFalse(OmekaContext::isOmekaDir($root));
    }

    public function testTheBootstrappedInstanceComesFromTheBootstrap(): void
    {
        $root = $this->fakeOmekaDir();
        $instance = $this->createStub(OmekaInstance::class);
        $bootstrappedPath = null;
        $context = new OmekaContext(null, $root, new FakeOmekaInstanceFactory(function (string $path) use ($instance, &$bootstrappedPath) {
            $bootstrappedPath = $path;
            return $instance;
        }));
        $this->assertSame($instance, $context->bootstrappedInstance());
        $this->assertSame($root, $bootstrappedPath);
    }

    public function testANotInstalledInstanceIsRefused(): void
    {
        $context = $this->contextWithStatus(false);
        $this->expectException(OmekaNotInstalledException::class);
        $this->expectExceptionMessage('Omeka S is not installed.');
        $context->installedInstance();
    }

    public function testAnInstalledInstanceIsElevated(): void
    {
        // the fake service manager has no authentication service: elevating is attempted and fails
        $context = $this->contextWithStatus(true);
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Failed to elevate privileges.');
        $context->installedInstance();
    }

    public function testTheReadyInstanceRefusesAnOmekaSThatIsNotInstalled(): void
    {
        $context = $this->contextWithStatus(false);
        $this->expectException(OmekaNotInstalledException::class);
        $context->readyInstance();
    }

    public function testTheReadyInstanceRefusesPendingMigrations(): void
    {
        $context = $this->contextWithStatus(true, needsMigration: true);
        $this->expectException(OmekaNeedsMigrationException::class);
        $context->readyInstance();
    }

    public function testAReadyInstanceIsElevated(): void
    {
        $context = $this->contextWithStatus(true);
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Failed to elevate privileges.');
        $context->readyInstance();
    }

    /** core:migrate's way in: pending migrations do not stop the installed instance (it gets as far as elevating). */
    public function testTheInstalledInstanceIgnoresPendingMigrations(): void
    {
        $context = $this->contextWithStatus(true, needsMigration: true);
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Failed to elevate privileges.');
        $context->installedInstance();
    }

    private function contextWithStatus(bool $isInstalled, bool $needsMigration = false): OmekaContext
    {
        $root = $this->fakeOmekaDir();
        $instance = $this->fakeOmekaInstance($root, isInstalled: $isInstalled, needsVersionUpdate: $needsMigration, needsMigration: $needsMigration);
        return new OmekaContext(null, $root, new FakeOmekaInstanceFactory(fn() => $instance));
    }
}
