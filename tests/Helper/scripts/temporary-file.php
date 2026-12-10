<?php
// A run that makes a temporary file and ends in the way $argv[1] says; prints the file's path first.
require __DIR__ . '/../../../vendor/autoload.php';

use OSC\Cli\Interrupts;
use OSC\Helper\TemporaryFile;

[, $ending, $folder] = $argv;
Interrupts::exitOnInterrupt();
$file = TemporaryFile::create($folder, 'osc-test-');
fwrite($file->handle(), 'secret');
echo $file->path(), "\n";

switch ($ending) {
    case 'exit':
        exit(0);
    case 'exception':
        throw new RuntimeException('boom');
    case 'fatal':
        // memory exhaustion: a fatal error, which PHP ends without destructors
        ini_set('memory_limit', '16M');
        $data = [];
        while (true) {
            $data[] = str_repeat('x', 1048576);
        }
    case 'interrupt':
    case 'terminate':
    case 'hangup':
        $signal = ['interrupt' => SIGINT, 'terminate' => SIGTERM, 'hangup' => SIGHUP][$ending];
        posix_kill(getmypid(), $signal);
        sleep(10);
        echo "still running\n";
        exit(0);
    case 'keep':
        $file->keepAs("{$folder}/kept");
        exit(0);
}
