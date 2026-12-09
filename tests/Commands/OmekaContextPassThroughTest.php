<?php
namespace Tests\Commands;

use LogicException;
use OSC\Cli\Application;
use OSC\Cli\Interactor;
use OSC\Cli\Reporter;
use OSC\Commands\AbstractCommand;
use OSC\Helper\Path;
use OSC\Omeka\OmekaContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Omeka\FakeOmekaDir;
use Tests\Support\CommandLine;

/** Commands resolve Omeka S through their Application's OmekaContext: its --base-path, its working directory. */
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

    private function command(string $name = 'test:context'): AbstractCommand
    {
        return new class ($name) extends AbstractCommand {
            public function execute(): void
            {
            }

            public function sub(string $name): AbstractCommand
            {
                return $this->subCommand($name);
            }

            public function context(): OmekaContext
            {
                return $this->omekaContext();
            }

            /** @return string[] */
            public function childArguments(array $arguments, array $globalOverrides = []): array
            {
                return $this->childProcessArguments($arguments, $globalOverrides);
            }
        };
    }

    /** An Application holding test:parent and test:context, its global options parsed from $globals. */
    private function application(array $globals, ?string $workingDirectory = null): Application
    {
        $app = new Application('test', workingDirectory: $workingDirectory);
        $app->io(new Interactor(null, 'php://memory'));
        $app->add($this->command('test:parent'));
        $app->add($this->command());
        $app->globalOptions()->parse(['omeka-s-cli', ...$globals, 'test:parent']);
        return $app;
    }

    public function testTheBasePathOptionIsResolved(): void
    {
        $root = $this->fakeOmekaDir();
        $command = CommandLine::parse($this->command(), ['test:context', '--base-path', $root]);
        $this->assertSame($root, $command->resolveOmekaPath());
    }

    public function testEachCommandResolvesItsOwnPath(): void
    {
        $a = $this->fakeOmekaDir();
        $b = $this->fakeOmekaDir();
        $first = CommandLine::parse($this->command(), ['test:context', '-b', $a]);
        $second = CommandLine::parse($this->command(), ['test:context', '-b', $b]);
        $this->assertSame($a, $first->resolveOmekaPath());
        $this->assertSame($b, $second->resolveOmekaPath());
    }

    public function testCommandsShareTheApplicationsContext(): void
    {
        $app = $this->application(['-b', $this->fakeOmekaDir()]);
        $context = $app->commands()['test:parent']->context();
        $this->assertSame($context, $app->commands()['test:context']->context());
        $this->assertSame($context, $app->omekaContext());
    }

    public function testTheWorkingDirectoryIsTheApplications(): void
    {
        $root = $this->fakeOmekaDir();
        $app = $this->application([], "{$root}/modules");
        $this->assertSame("{$root}/modules", $app->workingDirectory());
        $this->assertSame($root, $app->commands()['test:context']->resolveOmekaPath());
    }

    public function testASubCommandWorksOnTheSameOmekaSAtTheSameVerbosity(): void
    {
        $there = $this->fakeOmekaDir();
        $parent = $this->application(['-b', $there, '-q'])->commands()['test:parent'];

        $sub = $parent->sub('test:context');

        $this->assertSame($there, $sub->resolveOmekaPath());
        $this->assertSame(AbstractCommand::VERBOSITY_QUIET, $sub->reporter()->level());
    }

    public function testAMissingSubCommandIsAnError(): void
    {
        $parent = $this->application([])->commands()['test:parent'];
        $this->expectExceptionMessage("Required command 'module:nope' is not available.");
        $parent->sub('module:nope');
    }

    public function testAChildProcessGetsTheGlobalOptions(): void
    {
        $there = $this->fakeOmekaDir();
        $parent = $this->application(['-b', $there, '--debug', '--color', 'never', '--offline', '-q'])
            ->commands()['test:parent'];

        $arguments = $parent->childArguments(['module:upgrade', 'Common']);

        $this->assertSame(['module:upgrade', 'Common'], array_slice($arguments, 0, 2));
        $tail = implode(' ', array_slice($arguments, 2));
        foreach (["--base-path {$there}", '--color never', '--debug', '--offline', '--quiet'] as $expected) {
            $this->assertStringContainsString($expected, $tail);
        }
        $this->assertStringNotContainsString('--nested', $tail);
        $this->assertContains('--nested', $parent->childArguments(['module:upgrade', 'Common'], ['nested' => true]));
    }

    public function testAChildProcessGetsTheResolvedBasePath(): void
    {
        // without -b, the child is told where this command found Omeka S
        $there = $this->fakeOmekaDir();
        $parent = $this->application([], $there)->commands()['test:parent'];
        $arguments = $parent->childArguments(['module:upgrade', 'Common']);
        $this->assertSame(['--base-path', $there], array_slice($arguments, 2, 2));
    }

    public function testAnUnboundCommandSaysSo(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("Command 'test:context' is not added to an application.");
        $this->command()->verbosity();
    }

    public function testAnInvalidBasePathFailsHasOmekaInstance(): void
    {
        $command = CommandLine::parse($this->command(), ['test:context', '--base-path', $this->emptyTempDir() . '/nope']);
        $this->expectExceptionMessage('The provided base path does not exist.');
        $command->hasOmekaInstance();
    }
}
