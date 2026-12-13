<?php
namespace Tests\Support;

use Laminas\ModuleManager\ModuleManager as LaminasModuleManager;
use Laminas\Mvc\Application;
use Laminas\ServiceManager\ServiceManager;
use Omeka\Module\Manager as OmekaModuleManager;
use Omeka\Mvc\Status;
use OSC\Omeka\OmekaInstance;

/**
 * A running Omeka S for a test, without starting one: an OmekaInstance whose (real) service manager holds
 * stubs for the services the code under test asks for. Use in a TestCase.
 */
trait FakeOmekaInstance
{
    /**
     * @param array<string, ?array> $moduleConfigs Active module name => its whole config (null: a module without getConfig())
     * @param string[] $frameworkModules The framework modules (ApplicationConfig['modules']), loaded before them
     * @param bool $needsVersionUpdate Whether the code is newer than the installed version label
     * @param bool $needsMigration Whether database migrations are pending
     * @param \Throwable|null $connectionError What connecting to the database throws (null: it connects)
     */
    private function fakeOmekaInstance(
        string $path,
        array $moduleConfigs = [],
        bool $isInstalled = true,
        array $frameworkModules = ['Laminas\Router', 'Omeka'],
        bool $needsVersionUpdate = false,
        bool $needsMigration = false,
        ?\Throwable $connectionError = null,
    ): OmekaInstance {
        $loaded = [];
        foreach ($frameworkModules as $name) {
            $loaded[$name] = new \stdClass();
        }
        foreach ($moduleConfigs as $name => $config) {
            $loaded[$name] = $config === null ? new \stdClass() : new class ($config) {
                public function __construct(private readonly array $config)
                {
                }

                public function getConfig(): array
                {
                    return $this->config;
                }
            };
        }

        $laminasModules = $this->createStub(LaminasModuleManager::class);
        $laminasModules->method('getLoadedModules')->willReturn($loaded);
        $status = $this->createStub(Status::class);
        $status->method('isInstalled')->willReturn($isInstalled);
        $status->method('needsVersionUpdate')->willReturn($needsVersionUpdate);
        $status->method('needsMigration')->willReturn($needsMigration);

        // Omeka's Doctrine connection, as far as OmekaInstance uses it
        $connection = new class ($connectionError) {
            public function __construct(private readonly ?\Throwable $error)
            {
            }

            public function connect(): bool
            {
                if ($this->error !== null) {
                    throw $this->error;
                }
                return true;
            }
        };

        $services = new ServiceManager(['services' => [
            'ApplicationConfig' => ['modules' => $frameworkModules],
            'ModuleManager' => $laminasModules,
            'Omeka\ModuleManager' => $this->createStub(OmekaModuleManager::class),
            'Omeka\Status' => $status,
            'Omeka\Connection' => $connection,
        ]]);
        $application = $this->createStub(Application::class);
        $application->method('getServiceManager')->willReturn($services);

        return new OmekaInstance($path, $application);
    }
}
