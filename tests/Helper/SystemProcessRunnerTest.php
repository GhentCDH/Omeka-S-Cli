<?php
namespace Tests\Helper;

use OSC\Helper\ProcessResult;
use OSC\Helper\SystemProcessRunner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Runs real processes (sh, cat): the runner is a thin layer, its behaviour is in what the OS does. */
#[CoversClass(SystemProcessRunner::class)]
#[CoversClass(ProcessResult::class)]
class SystemProcessRunnerTest extends TestCase
{
    public function testStdoutGoesToTheCallbackAndStderrToTheResult(): void
    {
        $output = '';
        $result = (new SystemProcessRunner())->run(
            ['sh', '-c', 'printf out1; printf err >&2; printf out2'],
            function (string $chunk) use (&$output) {
                $output .= $chunk;
            }
        );
        $this->assertSame('out1out2', $output);
        $this->assertSame('err', $result->stderr);
        $this->assertTrue($result->isSuccessful());
    }

    public function testInputIsFedFromAGenerator(): void
    {
        $blocks = (function () {
            for ($i = 0; $i < 3; $i++) {
                yield str_repeat('x', 1048576);
            }
        })();
        $bytes = 0;
        (new SystemProcessRunner())->run(['cat'], function (string $chunk) use (&$bytes) {
            $bytes += strlen($chunk);
        }, $blocks);
        $this->assertSame(3 * 1048576, $bytes);
    }

    public function testTheExitCodeIsReturned(): void
    {
        $result = (new SystemProcessRunner())->run(['sh', '-c', 'exit 3']);
        $this->assertSame(3, $result->exitCode);
        $this->assertFalse($result->isSuccessful());
    }

    public function testStderrIsCapped(): void
    {
        $result = (new SystemProcessRunner())->run(['sh', '-c', 'head -c 200000 /dev/zero | tr "\000" e >&2']);
        $this->assertSame(65536, strlen($result->stderr));
    }

    public function testAToolThatCannotStartIsAnError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Could not start '/nonexistent/tool'");
        (new SystemProcessRunner())->run(['/nonexistent/tool']);
    }
}
