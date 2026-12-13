<?php

namespace OSC\Commands\Database;

use OSC\Commands\AbstractCommand;
use OSC\Database\ClientTools;
use OSC\Database\ClientToolsLocator;
use OSC\Database\DatabaseObjects;
use OSC\Database\PdoDatabase;
use OSC\Helper\Config\DatabaseConfig;
use OSC\Helper\SystemProcessRunner;
use PDO;

/**
 * The db:* commands: they read config/database.ini only and never start Omeka S, so they also work
 * on an instance that is broken.
 */
abstract class AbstractDatabaseCommand extends AbstractCommand
{
    private ?DatabaseConfig $databaseConfig = null;

    private ?PDO $connection = null;

    private ?DatabaseObjects $database = null;

    private ?ClientTools $clientTools = null;

    protected function databaseConfig(): DatabaseConfig
    {
        return $this->databaseConfig ??= DatabaseConfig::fromOmekaPath($this->getOmekaPath());
    }

    protected function connection(): PDO
    {
        return $this->connection ??= $this->databaseConfig()->connect();
    }

    protected function database(): DatabaseObjects
    {
        return $this->database ??= new PdoDatabase($this->connection(), $this->databaseConfig()->getDbname());
    }

    protected function clientTools(): ClientTools
    {
        return $this->clientTools ??= (new ClientToolsLocator(new SystemProcessRunner()))->locate();
    }
}
