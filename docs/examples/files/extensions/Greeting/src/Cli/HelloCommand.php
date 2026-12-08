<?php
namespace Greeting\Cli;

use OSC\Extension\Command;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;
use OSC\Extension\OutputFormat;

class HelloCommand implements Command
{
    public function configure(Definition $definition): void
    {
        $definition
            ->name('greeting:hello')
            ->description('Greet someone')
            ->argument('<name>', 'Who to greet')
            ->outputFormats(OutputFormat::Table, OutputFormat::Json);
    }

    public function execute(Input $input, Context $context): int
    {
        $name = $input->value('name');
        $context->reporter()->info("Greeting {$name}");
        $context->output()->formatted([['greeting' => "Hello, {$name}!"]], OutputFormat::Table);
        return 0;
    }
}
