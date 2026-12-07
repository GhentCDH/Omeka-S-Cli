<?php

namespace OSC\Omeka;

use Laminas\Mvc\Application;
use Laminas\ServiceManager\ServiceManager;
use Omeka\Api\Manager as ApiManager;
use Omeka\Mvc\Status;

/**
 * A running Omeka S in this process. It exists only after the bootstrap (OmekaInstanceFactory); where
 * Omeka S is and whether it is installed is OmekaContext's business.
 */
class OmekaInstance implements \OSC\Extension\Omeka
{
    private string $path;

    public function __construct(string $path, private Application $application)
    {
        $this->path = rtrim($path, DIRECTORY_SEPARATOR);
    }

    public function getApplication(): Application
    {
        return $this->application;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getApi(): ApiManager
    {
        return $this->getServiceManager()->get('Omeka\ApiManager');
    }

    public function getStatus(): Status
    {
        return $this->getServiceManager()->get('Omeka\Status');
    }

    public function getServiceManager(): ServiceManager
    {
        return $this->application->getServiceManager();
    }
}
