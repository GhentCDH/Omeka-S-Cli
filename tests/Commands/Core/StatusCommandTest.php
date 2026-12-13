<?php
namespace Tests\Commands\Core;

use OSC\Commands\AbstractCommand;
use OSC\Commands\Core\StatusCommand;
use OSC\Exceptions\OmekaDatabaseUnreachableException;
use OSC\Omeka\OmekaContext;
use OSC\Omeka\OmekaInstance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\CommandLine;
use Tests\Support\FakeOmekaInstance;

/** core:status answers through its exit code: 0 yes, 1 no, an error when it can't check. */
#[CoversClass(StatusCommand::class)]
#[UsesClass(AbstractCommand::class)]
#[UsesClass(OmekaInstance::class)]
#[UsesClass(OmekaDatabaseUnreachableException::class)]
class StatusCommandTest extends TestCase
{
    use FakeOmekaInstance;

    private function statusCommand(OmekaInstance $instance, string $flag): StatusCommand
    {
        $context = $this->createStub(OmekaContext::class);
        $context->method('bootstrappedInstance')->willReturn($instance);
        $command = new class ($context) extends StatusCommand {
            public function __construct(private OmekaContext $context)
            {
                parent::__construct();
            }

            protected function omekaContext(): OmekaContext
            {
                return $this->context;
            }
        };
        CommandLine::parse($command, ['core:status', $flag]);
        return $command;
    }

    public function testIsInstalledIsZeroForAnInstalledOmekaS(): void
    {
        $this->assertSame(0, $this->statusCommand($this->fakeOmekaInstance('/var/www/omeka-s'), '--is-installed')->execute());
    }

    public function testIsInstalledIsOneForAnEmptyDatabase(): void
    {
        $instance = $this->fakeOmekaInstance('/var/www/omeka-s', isInstalled: false);
        $this->assertSame(1, $this->statusCommand($instance, '--is-installed')->execute());
    }

    public function testIsInstalledFailsWhenTheDatabaseCantBeReached(): void
    {
        $instance = $this->fakeOmekaInstance('/var/www/omeka-s', isInstalled: false, connectionError: new \RuntimeException('refused'));
        $this->expectException(OmekaDatabaseUnreachableException::class);
        $this->statusCommand($instance, '--is-installed')->execute();
    }

    public function testIsReadyFailsWhenTheDatabaseCantBeReached(): void
    {
        $instance = $this->fakeOmekaInstance('/var/www/omeka-s', isInstalled: false, connectionError: new \RuntimeException('refused'));
        $this->expectException(OmekaDatabaseUnreachableException::class);
        $this->statusCommand($instance, '--is-ready')->execute();
    }
}
