<?php
namespace Tests\Cli;

use OSC\Cli\Application;
use OSC\Cli\ColorMode;
use OSC\Cli\Colors;
use OSC\Cli\Interactor;
use OSC\Commands\AbstractCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** --color applies wherever it is on the command line, also after --help (which prints and exits). */
#[CoversClass(Application::class)]
class ApplicationColorTest extends TestCase
{
    private string $file;
    /** The colour mode when the application first exits (help prints, then exits). */
    private ?ColorMode $modeAtExit = null;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'osc-app-color-');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        Colors::reset();
    }

    private function app(): Application
    {
        // in a test onExit returns instead of exiting, so parsing goes on: record the mode help printed with
        $app = new Application('test', '1.0', function (int $exitCode = 0) {
            $this->modeAtExit ??= Colors::mode();
            return $exitCode;
        });
        $app->io(new Interactor(null, $this->file));
        $app->add(new class ('test:color') extends AbstractCommand {
            public function execute(): void
            {
            }
        });
        return $app;
    }

    public function testColorAfterACommandsHelpStillCounts(): void
    {
        $this->app()->handle(['omeka-s-cli', 'test:color', '--help', '--color', 'never']);
        $this->assertSame(ColorMode::Never, $this->modeAtExit);
        $this->assertStringContainsString('test:color', (string) file_get_contents($this->file));
    }

    public function testColorAfterTheApplicationsHelpStillCounts(): void
    {
        $this->app()->handle(['omeka-s-cli', '--help', '--color=always']);
        $this->assertSame(ColorMode::Always, $this->modeAtExit);
    }
}
