<?php
return [
    'omeka_s_cli' => [
        'api' => '^0.1',
        'commands' => [
            \CliTestModule\Cli\HelloCommand::class,
            \CliTestModule\Cli\FailCommand::class,
            \CliTestModule\Cli\HijackCommand::class,
            'CliTestModule\Cli\Missing',
        ],
    ],
];
