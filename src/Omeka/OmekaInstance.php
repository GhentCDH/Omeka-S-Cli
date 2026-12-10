<?php

namespace OSC\Omeka;

use Laminas\Mvc\Application;
use Laminas\ServiceManager\ServiceManager;
use Omeka\Api\Manager as ApiManager;
use Omeka\Mvc\Status;
use OSC\Exceptions\OmekaNeedsMigrationException;
use OSC\Exceptions\OmekaNotInstalledException;

/**
 * A running Omeka S in this process. It exists only after the bootstrap (OmekaInstanceFactory); where
 * Omeka S is, and what can be known without starting it, is OmekaContext's business.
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

    /** @throws OmekaNotInstalledException When Omeka S is not installed (no database tables yet) */
    public function assertInstalled(): void
    {
        if (!$this->getStatus()->isInstalled()) {
            throw new OmekaNotInstalledException();
        }
    }

    /**
     * Ready to work on: installed, and no database migrations pending (what core:status --is-ready means).
     *
     * The installed version label is compared first (a cached setting), and only an outdated label leads to
     * the migration lookup (a glob and a query), so an up-to-date Omeka S costs no more. Omeka S and
     * core:migrate update the label with the migrations, so pending migrations behind a current label do not
     * arise. An outdated label without migrations (a release without schema changes) is ready.
     *
     * @throws OmekaNotInstalledException   When Omeka S is not installed
     * @throws OmekaNeedsMigrationException When database migrations are pending
     */
    public function assertReady(): void
    {
        $this->assertInstalled();
        $status = $this->getStatus();
        if ($status->needsVersionUpdate() && $status->needsMigration()) {
            throw new OmekaNeedsMigrationException();
        }
    }

    public function getServiceManager(): ServiceManager
    {
        return $this->application->getServiceManager();
    }
}
