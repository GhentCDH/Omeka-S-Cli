<?php
namespace Tests\Omeka;

/** A directory that looks like an Omeka S installation to OmekaContext::isOmekaDir(); removed in tearDown. */
trait FakeOmekaDir
{
    /** @var string[] The temporary parent directories created so far */
    private array $fakeOmekaParents = [];

    /**
     * Create <new temp dir>/omeka with bootstrap.php, application/config/application.config.php,
     * application/Module.php (version 4.2.1), modules/, themes/ and files/.
     *
     * @return string Its realpath
     */
    private function fakeOmekaDir(): string
    {
        $parent = sys_get_temp_dir() . '/osc-omeka-' . bin2hex(random_bytes(6));
        $root = $parent . '/omeka';
        mkdir($root . '/application/config', 0777, true);
        foreach (['modules', 'themes', 'files'] as $dir) {
            mkdir("{$root}/{$dir}");
        }
        file_put_contents("{$root}/bootstrap.php", '<?php');
        file_put_contents("{$root}/application/config/application.config.php", '<?php return [];');
        file_put_contents("{$root}/application/Module.php", "<?php class Module { const VERSION = '4.2.1'; }");
        $this->fakeOmekaParents[] = $parent;
        return realpath($root);
    }

    /** An empty temporary directory, removed with the fake Omeka S directories. */
    private function emptyTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/osc-empty-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $this->fakeOmekaParents[] = $dir;
        return realpath($dir);
    }

    private function removeFakeOmekaDirs(): void
    {
        foreach ($this->fakeOmekaParents as $parent) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($parent, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($parent);
        }
        $this->fakeOmekaParents = [];
    }
}
