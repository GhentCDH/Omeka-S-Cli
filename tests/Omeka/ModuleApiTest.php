<?php
namespace Tests\Omeka;

use OSC\Omeka\ModuleApi;
use OSC\Omeka\OmekaInstance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeOmekaInstance;

#[CoversClass(ModuleApi::class)]
#[UsesClass(OmekaInstance::class)]
class ModuleApiTest extends TestCase
{
    use FakeOmekaInstance;

    public function testModuleConfigsReadsEachActiveModulesOwnEntry(): void
    {
        $instance = $this->fakeOmekaInstance('/srv/omeka', [
            'Demo' => ['omeka_s_cli' => ['commands' => ['Demo\Cli\ListCommand']], 'view_manager' => []],
            'Plain' => ['view_manager' => []],
            'NoConfig' => null,
        ]);
        $this->assertSame(
            ['Demo' => ['commands' => ['Demo\Cli\ListCommand']], 'Plain' => null, 'NoConfig' => null],
            (new ModuleApi($instance))->moduleConfigs('omeka_s_cli')
        );
    }
}
