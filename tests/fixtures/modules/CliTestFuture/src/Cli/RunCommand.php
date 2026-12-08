<?php
namespace CliTestFuture\Cli;

use OSC\Extension\Command;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;

/** Left out: its module needs extension API ^99. */
class RunCommand implements Command
{
    public function configure(Definition $definition): void
    {
        $definition->name('cli-future:run');
    }

    public function execute(Input $input, Context $context): int
    {
        return 0;
    }
}
