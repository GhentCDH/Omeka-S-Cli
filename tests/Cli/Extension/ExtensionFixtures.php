<?php
/**
 * Extension command classes for the discovery tests (not a test class). Test classes are not autoloaded,
 * so the tests that use them require_once this file.
 */
namespace Tests\Cli\Extension\Fixtures;

use OSC\Extension\Command;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;
use OSC\Extension\OutputFormat;

/** demo:list, offers Json; prints 'demo' and exits with 3. */
class DemoListCommand implements Command
{
    public function configure(Definition $definition): void
    {
        $definition->name('demo:list')->description('List demos')->outputFormats(OutputFormat::Json);
    }

    public function execute(Input $input, Context $context): int
    {
        $context->output()->raw('demo');
        return 3;
    }
}

class DemoShowCommand implements Command
{
    public function configure(Definition $definition): void
    {
        $definition->name('demo:show');
    }

    public function execute(Input $input, Context $context): int
    {
        return 0;
    }
}

class NotACommand
{
}

class ThrowingConstructorCommand implements Command
{
    public function __construct()
    {
        throw new \RuntimeException('boom');
    }

    public function configure(Definition $definition): void
    {
    }

    public function execute(Input $input, Context $context): int
    {
        return 0;
    }
}

class ThrowingConfigureCommand implements Command
{
    public function configure(Definition $definition): void
    {
        throw new \RuntimeException('bad config');
    }

    public function execute(Input $input, Context $context): int
    {
        return 0;
    }
}

class UnprefixedCommand implements Command
{
    public function configure(Definition $definition): void
    {
        $definition->name('list');
    }

    public function execute(Input $input, Context $context): int
    {
        return 0;
    }
}

class ReservedPrefixCommand implements Command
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

class NamelessCommand implements Command
{
    public function configure(Definition $definition): void
    {
        $definition->description('No name');
    }

    public function execute(Input $input, Context $context): int
    {
        return 0;
    }
}

class GlobalFlagCommand implements Command
{
    public function configure(Definition $definition): void
    {
        $definition->name('demo:flag')->option('--offline', 'Clashes with the global option');
    }

    public function execute(Input $input, Context $context): int
    {
        return 0;
    }
}
