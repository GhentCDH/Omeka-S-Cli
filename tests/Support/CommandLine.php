<?php

namespace Tests\Support;

use OSC\Cli\Application;
use OSC\Cli\Interactor;
use OSC\Commands\AbstractCommand;

/**
 * Parses a command line for a command in a test, as the Application does: the command is added to a new
 * Application (its io on memory streams), the global options are taken out of argv first, the command
 * parses the rest. Tests that read a global value (verbosity, base path) or reach reporter() use it.
 */
final class CommandLine
{
    /**
     * @param string[] $argv The command line, starting with the command name, e.g. ['test:run', '-q', '--json']
     */
    public static function parse(AbstractCommand $command, array $argv): AbstractCommand
    {
        $application = new Application('omeka-s-cli', 'test');
        $application->io(new Interactor(null, 'php://memory'));
        $application->add($command);
        $rest = $application->globalOptions()->parse(['omeka-s-cli', ...$argv]);
        $command->parse(array_slice($rest, 1));
        return $command;
    }
}
