<?php
namespace Greeting\Cli;

use Omeka\Api\Exception\NotFoundException;
use OSC\Extension\Command;
use OSC\Extension\Context;
use OSC\Extension\Definition;
use OSC\Extension\Input;
use OSC\Extension\OutputFormat;

class UserCommand implements Command
{
    public function configure(Definition $definition): void
    {
        $definition
            ->name('greeting:user')
            ->description('Greet a user of this Omeka S, by ID or email')
            // the filter turns what was typed into the lookup: an ID or an email
            ->argument('<user>', 'User ID or email', fn (string $user): array => ctype_digit($user)
                ? ['id' => (int) $user]
                : ['email' => $user])
            ->option('--ignore-not-found', 'Exit with 0 when the user does not exist')
            ->outputFormats(OutputFormat::Table, OutputFormat::Json);
    }

    public function execute(Input $input, Context $context): int
    {
        $lookup = $input->value('user');
        try {
            $user = $context->omeka()->getApi()->read('users', $lookup)->getContent();
        } catch (NotFoundException) {
            $notFound = "User '" . current($lookup) . "' was not found.";
            if ($input->value('ignoreNotFound')) {
                $context->reporter()->warning("{$notFound} Nothing to do.");
                return 0;
            }
            throw new \RuntimeException($notFound);
        }
        $context->output()->formatted([['greeting' => "Hello, {$user->name()}!"]], OutputFormat::Table);
        return 0;
    }
}
