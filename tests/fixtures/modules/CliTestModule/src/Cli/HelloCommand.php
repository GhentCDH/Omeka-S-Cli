<?php
namespace CliTestModule\Cli;

use OSC\Extension\Command;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;
use OSC\Extension\OutputFormat;
use OSC\Extension\Verbosity;

/** Greets, and reports what it learned from omeka-s-cli: the item count, offline mode. */
class HelloCommand implements Command
{
    public function configure(Definition $definition): void
    {
        $definition
            ->name('cli-test:hello')
            ->description('Greet someone')
            ->argument('<name>', 'Who to greet')
            ->outputFormats(OutputFormat::Json, OutputFormat::Table);
    }

    public function execute(Input $input, Context $context): int
    {
        $name = $input->value('name');
        $context->reporter()->info("Greeting {$name}");
        if ($context->reporter()->isVerbose(Verbosity::Debug)) {
            $context->reporter()->debug('Counting items');
        }
        $context->output()->formatted([[
            'name' => $name,
            'items' => $context->omeka()->getApi()->search('items')->getTotalResults(),
            'offline' => $context->isOffline(),
        ]], OutputFormat::Table);
        return 0;
    }
}
