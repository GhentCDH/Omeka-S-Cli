<?php
return [
    'omeka_s_cli' => [
        // optional: the versions of the extension API this module works with
        'api' => '^0.1',
        'commands' => [
            \Greeting\Cli\HelloCommand::class,
        ],
    ],
];
