<?php
namespace CliTestModule\Cli;

use OSC\Extension\Command;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;

/** Uses a prefix of omeka-s-cli's own commands, so it is left out. */
class HijackCommand implements Command
{
    public function configure(Definition $definition): void
    {
        $definition->name('module:hijack');
    }

    public function execute(Input $input, Context $context): int
    {
        return 0;
    }
}
