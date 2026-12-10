<?php
namespace OSC\Commands\Core;

use OSC\Commands\AbstractCommand;
use Omeka\Db\Migration\Manager as MigrationManager;
use Omeka\Mvc\Status;
use Omeka\Settings\Settings;

class MigrateCommand extends AbstractCommand
{
    public function __construct()
    {
        parent::__construct('core:migrate', 'Upgrade Omeka S database if needed');
    }

    public function execute(): void
    {
        // the one command that works on an Omeka S with pending migrations: getOmekaInstance() refuses it
        $serviceLocator = $this->omekaContext()->installedInstance()->getServiceManager();
        /** @var MigrationManager $migrationManager */
        $migrationManager = $serviceLocator->get('Omeka\MigrationManager');
        /** @var Status $status */
        $status = $serviceLocator->get('Omeka\Status');
        /** @var Settings $settings */
        $settings = $serviceLocator->get('Omeka\Settings');

        if (!$status->needsMigration()) {
            // a release without migrations: only the installed version is behind (Omeka's web app sets it on the next request)
            if ($status->needsVersionUpdate()) {
                $settings->set('version', $status->getVersion());
                $this->info("No migrations required. Installed version set to {$status->getVersion()}.");
                return;
            }
            $this->info('Database is up to date. No migrations required.');
            return;
        }

        $this->info(
            'Database migrations required. Starting upgrade process',
            work: fn () => $migrationManager->upgrade()
        );
        // as Omeka's MigrateController: the installed version follows the migrations
        $settings->set('version', $status->getVersion());

        $this->success("Database migrated.");
    }
}
