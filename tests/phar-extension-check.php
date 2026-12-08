<?php
/**
 * Checks that the PHAR keeps OSC\Extension unprefixed: extension modules implement the contracts by
 * their real names, so a scoped copy would make every extension command fail.
 *
 * Usage: php tests/phar-extension-check.php <path to omeka-s-cli.phar>
 */
$phar = $argv[1] ?? null;
if ($phar === null || !is_file($phar)) {
    fwrite(STDERR, "Usage: php phar-extension-check.php <path to the PHAR>\n");
    exit(1);
}

$files = [
    'vendor/omeka-s-contrib/omeka-s-cli-extension/src/Command.php',
    'vendor/omeka-s-contrib/omeka-s-cli-extension/src/Verbosity.php',
    'src/Cli/Extension/ExtensionCommandAdapter.php',
];
foreach ($files as $file) {
    $code = @file_get_contents("phar://{$phar}/{$file}");
    if ($code === false) {
        fwrite(STDERR, "{$file} is not in {$phar}.\n");
        exit(1);
    }
    if (str_contains($code, '_OmekaSCli\\OSC\\Extension')) {
        fwrite(STDERR, "{$file} uses _OmekaSCli\\OSC\\Extension: the PHAR prefixes the extension contracts.\n");
        exit(1);
    }
    if (!str_contains($code, 'OSC\\Extension')) {
        fwrite(STDERR, "{$file} does not mention OSC\\Extension.\n");
        exit(1);
    }
}
echo "OSC\\Extension is unprefixed in {$phar}.\n";
