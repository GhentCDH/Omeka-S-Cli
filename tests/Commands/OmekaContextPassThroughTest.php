<?php
namespace Tests\Commands;

use OSC\Cli\Reporter;
use OSC\Commands\AbstractCommand;
use OSC\Helper\Path;
use OSC\Omeka\OmekaContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Omeka\FakeOmekaDir;

/** Each command resolves Omeka S through its own OmekaContext, built from its current --base-path. */
#[CoversClass(AbstractCommand::class)]
#[UsesClass(OmekaContext::class)]
#[UsesClass(Reporter::class)]
#[UsesClass(Path::class)]
class OmekaContextPassThroughTest extends TestCase
{
    use FakeOmekaDir;

    protected function tearDown(): void
    {
        $this->removeFakeOmekaDirs();
    }

    private function command(): AbstractCommand
    {
        return new class ('test:context') extends AbstractCommand {
            public function execute(): void
            {
            }
        };
    }

    public function testTheBasePathOptionIsResolved(): void
    {
        $root = $this->fakeOmekaDir();
        $command = $this->command();
        $command->parse(['omeka-s-cli', '--base-path', $root]);
        $this->assertSame($root, $command->resolveOmekaPath());
    }

    public function testAPrimedBasePathIsResolvedAgain(): void
    {
        $a = $this->fakeOmekaDir();
        $b = $this->fakeOmekaDir();
        $command = $this->command();
        $command->primeValue('basePath', $a);
        $this->assertSame($a, $command->resolveOmekaPath());
        $command->primeValue('basePath', $b);
        $this->assertSame($b, $command->resolveOmekaPath());
    }

    public function testEachCommandResolvesItsOwnPath(): void
    {
        $a = $this->fakeOmekaDir();
        $b = $this->fakeOmekaDir();
        $first = $this->command()->primeValue('basePath', $a);
        $second = $this->command()->primeValue('basePath', $b);
        $this->assertSame($a, $first->resolveOmekaPath());
        $this->assertSame($b, $second->resolveOmekaPath());
    }

    public function testAnInvalidBasePathFailsHasOmekaInstance(): void
    {
        $command = $this->command();
        $command->parse(['omeka-s-cli', '--base-path', $this->emptyTempDir() . '/nope']);
        $this->expectExceptionMessage('The provided base path does not exist.');
        $command->hasOmekaInstance();
    }
}
