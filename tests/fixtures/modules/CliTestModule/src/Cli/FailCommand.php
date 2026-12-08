<?php
namespace CliTestModule\Cli;

use OSC\Extension\Command;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;

/** Fails with exit code 3. */
class FailCommand implements Command
{
    public function configure(Definition $definition): void
    {
        $definition->name('cli-test:fail')->description('Fail on purpose');
    }

    public function execute(Input $input, Context $context): int
    {
        $context->reporter()->error('cli-test failed on purpose');
        return 3;
    }
}
