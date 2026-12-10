<?php
namespace Tests\Commands;

use OSC\Commands\AbstractCommand;
use OSC\Omeka\OmekaContext;
use OSC\Omeka\OmekaInstance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** A command works on the ready Omeka S (installed, migrated, elevated): its context's readyInstance(). */
#[CoversClass(AbstractCommand::class)]
class ReadyInstanceTest extends TestCase
{
    private function command(OmekaContext $context): AbstractCommand
    {
        return new class ('test:ready', $context) extends AbstractCommand {
            public function __construct(string $name, private OmekaContext $context)
            {
                parent::__construct($name);
            }

            protected function omekaContext(): OmekaContext
            {
                return $this->context;
            }

            public function execute(): void
            {
            }
        };
    }

    public function testTheInstanceIsTheContextsReadyInstance(): void
    {
        $instance = $this->createStub(OmekaInstance::class);
        $context = $this->createMock(OmekaContext::class);
        $context->expects($this->once())->method('readyInstance')->willReturn($instance);
        $context->expects($this->never())->method('installedInstance');

        $this->assertSame($instance, $this->command($context)->getOmekaInstance());
    }
}
