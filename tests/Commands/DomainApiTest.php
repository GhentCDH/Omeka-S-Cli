<?php
namespace Tests\Commands;

use Laminas\ServiceManager\ServiceManager;
use Omeka\Module\Manager as ModuleManager;
use OSC\Commands\AbstractCommand;
use OSC\Omeka\ModuleApi;
use OSC\Omeka\OmekaInstance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/** A command keeps one API object, so a reload and the reads after it go through the same object. */
#[CoversClass(AbstractCommand::class)]
#[UsesClass(ModuleApi::class)]
class DomainApiTest extends TestCase
{
    public function testTheModuleApiIsSharedWithinACommand(): void
    {
        $instance = $this->createStub(OmekaInstance::class);
        $instance->method('getServiceManager')->willReturn(new ServiceManager([
            'services' => ['Omeka\ModuleManager' => $this->createStub(ModuleManager::class)],
        ]));
        $command = new class ('test:modules', $instance) extends AbstractCommand {
            public function __construct(string $name, private OmekaInstance $instance)
            {
                parent::__construct($name);
            }
            public function getOmekaInstance(): OmekaInstance
            {
                return $this->instance;
            }
            public function exposedModuleApi(): ModuleApi
            {
                return $this->moduleApi();
            }
            public function execute(): void
            {
            }
        };

        $this->assertSame($command->exposedModuleApi(), $command->exposedModuleApi());
    }
}
