<?php
return [
    'omeka_s_cli' => [
        'api' => '^99',
        'commands' => [\CliTestFuture\Cli\RunCommand::class],
    ],
];
