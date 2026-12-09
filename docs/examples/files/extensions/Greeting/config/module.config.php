<?php
return [
    'omeka_s_cli' => [
        // optional: the versions of the extension API this module works with
        'api' => '^0.2',
        'commands' => [
            \Greeting\Cli\HelloCommand::class,
            \Greeting\Cli\UserCommand::class,
        ],
    ],
];
