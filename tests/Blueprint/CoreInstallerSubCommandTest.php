<?php
namespace Tests\Blueprint;

use OSC\Blueprint\Blueprint;
use OSC\Blueprint\CoreInstaller;
use OSC\Cli\Application;
use OSC\Cli\Interactor;
use OSC\Cli\Reporter;
use OSC\Commands\AbstractCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The core commands CoreInstaller runs share the deploy's Application: they work on the deploy's
 * --base-path (the $targetPath it is given) without being primed, and are nested.
 */
#[CoversClass(CoreInstaller::class)]
#[UsesClass(Blueprint::class)]
#[UsesClass(AbstractCommand::class)]
class CoreInstallerSubCommandTest extends TestCase
{
    public function testTheCoreCommandsAreNestedOnTheDeploysBasePath(): void
    {
        $target = sys_get_temp_dir() . '/osc-core-installer-' . uniqid();
        $app = new Application('test');
        $app->io(new Interactor(null, 'php://memory'));
        $deploy = new class ('blueprint:deploy') extends AbstractCommand {
        };
        $download = new class ('core:download') extends AbstractCommand {
            public ?array $ran = null;

            public function execute(?string $version, string $path): void
            {
                $this->ran = ['isNested' => $this->isNested(), 'basePath' => $this->basePath(), 'path' => $path];
            }
        };
        $app->add($deploy);
        $app->add($download);
        $app->globalOptions()->parse(['omeka-s-cli', 'blueprint:deploy', '-b', $target]);

        (new CoreInstaller($deploy, $this->createStub(Reporter::class)))
            ->download(new Blueprint(['preferredVersions' => ['omeka' => '4.1.1']]), $target);

        $this->assertSame(['isNested' => true, 'basePath' => $target, 'path' => $target], $download->ran);
    }
}
