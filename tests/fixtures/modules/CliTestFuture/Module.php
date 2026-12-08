<?php
namespace CliTestFuture;

use Omeka\Module\AbstractModule;

/** A module for omeka-s-cli's integration tests of extension commands. */
class Module extends AbstractModule
{
    public function getConfig()
    {
        return include __DIR__ . '/config/module.config.php';
    }
}
