<?php
namespace Tests\Omeka;

use Laminas\Mvc\Application;
use LogicException;
use OSC\Omeka\OmekaInstance;
use OSC\Omeka\OmekaInstanceFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/** A factory that counts its bootstraps instead of starting Omeka S. */
class CountingOmekaInstanceFactory extends OmekaInstanceFactory
{
    public static int $bootstraps = 0;
    public static ?Application $application = null;

    protected static function bootstrap(string $path): OmekaInstance
    {
        self::$bootstraps++;
        return new OmekaInstance($path, self::$application);
    }

    public static function configOf(string $path): array
    {
        return static::applicationConfig($path);
    }
}

#[CoversClass(OmekaInstanceFactory::class)]
#[UsesClass(OmekaInstance::class)]
class OmekaInstanceFactoryTest extends TestCase
{
    use FakeOmekaDir;

    protected function setUp(): void
    {
        CountingOmekaInstanceFactory::$application = $this->createStub(Application::class);
    }

    protected function tearDown(): void
    {
        OmekaInstanceFactory::reset();
        CountingOmekaInstanceFactory::$bootstraps = 0;
        CountingOmekaInstanceFactory::$application = null;
        $this->removeFakeOmekaDirs();
    }

    public function testBootstrapsOncePerProcess(): void
    {
        $first = CountingOmekaInstanceFactory::createInstance('/srv/omeka');
        $second = CountingOmekaInstanceFactory::createInstance('/srv/omeka');
        $this->assertSame($first, $second);
        $this->assertSame(1, CountingOmekaInstanceFactory::$bootstraps);
    }

    public function testTheSameDirectoryWrittenDifferentlyIsTheSameInstance(): void
    {
        $first = CountingOmekaInstanceFactory::createInstance('/srv/omeka');
        $second = CountingOmekaInstanceFactory::createInstance('/srv/omeka/');
        $this->assertSame($first, $second);
        $this->assertSame(1, CountingOmekaInstanceFactory::$bootstraps);
    }

    public function testAnotherDirectoryIsRefused(): void
    {
        CountingOmekaInstanceFactory::createInstance('/srv/omeka');
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Omeka S at /srv/omeka is already running in this process; cannot start the one at /srv/other.');
        CountingOmekaInstanceFactory::createInstance('/srv/other');
    }

    public function testAFailedBootstrapClosesItsOutputBuffer(): void
    {
        $root = $this->fakeOmekaDir();
        file_put_contents("{$root}/bootstrap.php", "<?php echo 'omeka output';");
        $level = ob_get_level();
        $this->expectOutputString('');
        try {
            OmekaInstanceFactory::createInstance($root);
            $this->fail('The bootstrap should have failed.');
        } catch (\Exception $e) {
            $this->assertStringStartsWith('Failed to initialize Omeka S instance:', $e->getMessage());
        }
        $this->assertSame($level, ob_get_level());
    }

    public function testAFailedBootstrapRestoresTheWorkingDirectory(): void
    {
        $root = $this->fakeOmekaDir();
        file_put_contents("{$root}/bootstrap.php", "<?php chdir('/');");
        $cwd = getcwd();
        try {
            OmekaInstanceFactory::createInstance($root);
            $this->fail('The bootstrap should have failed.');
        } catch (\Exception) {
        }
        $this->assertSame($cwd, getcwd());
    }

    /** @param string $config The PHP of application/config/application.config.php */
    private function configFrom(string $config): array
    {
        $root = $this->fakeOmekaDir();
        file_put_contents("{$root}/application/config/application.config.php", $config);
        return CountingOmekaInstanceFactory::configOf($root);
    }

    public function testTheDatabaseConnectTimeoutIsCapped(): void
    {
        $this->assertSame(
            ['modules' => ['Omeka'], 'connection' => ['host' => 'db', 'driverOptions' => [\PDO::ATTR_TIMEOUT => 5]]],
            $this->configFrom("<?php return ['modules' => ['Omeka'], 'connection' => ['host' => 'db']];")
        );
    }

    public function testAConnectTimeoutInTheConfigIsKept(): void
    {
        $config = $this->configFrom('<?php return ["connection" => ["host" => "db", "driverOptions" => [\PDO::ATTR_TIMEOUT => 20, \PDO::ATTR_PERSISTENT => true]]];');
        $this->assertSame([\PDO::ATTR_TIMEOUT => 20, \PDO::ATTR_PERSISTENT => true], $config['connection']['driverOptions']);
    }

    public function testAConfigWithoutConnectionIsLeftToOmeka(): void
    {
        $this->assertSame(['modules' => []], $this->configFrom("<?php return ['modules' => []];"));
    }
}

