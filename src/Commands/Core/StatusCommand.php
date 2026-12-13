<?php
namespace OSC\Commands\Core;

use OSC\Commands\AbstractCommand;
use Omeka\Mvc\Status;
use OSC\Extension\OutputFormat;

class StatusCommand extends AbstractCommand
{
    public function __construct()
    {
        parent::__construct('core:status', 'Get Omeka S core status');
        $this->outputFormats(OutputFormat::Json);
        $this->option('--is-installed', 'Check if Omeka S is installed (exit code 0 if yes, 1 if no, 255 if it can\'t be checked)', 'boolval');
        $this->option('--needs-migration', 'Check if Omeka S needs migration (exit code 0 if yes, 1 if no, 255 if it can\'t be checked)', 'boolval');
        $this->option('--is-ready', 'Check if Omeka S is ready (installed and no migrations needed, exit code 0 if yes, 1 if no, 255 if it can\'t be checked)', 'boolval');
    }

    public function execute(): int {
        $instance = $this->getBootstrappedOmekaInstance();

        /** @var Status $status */
        $status = $instance->getServiceManager()->get('Omeka\Status');

        // an error, not "not installed", when the database can't be reached
        $isInstalled = $instance->isInstalled();
        $needsMigration = $isInstalled && $status->needsMigration();

        // Handle check options
        if ($this->values()['isInstalled'] ?? false) {
            return $isInstalled ? 0 : 1;
        }

        if ($this->values()['needsMigration'] ?? false) {
            return $needsMigration ? 0 : 1;
        }

        if ($this->values()['isReady'] ?? false) {
            return ($isInstalled && !$needsMigration) ? 0 : 1;
        }

        // Default: output status
        if ($this->outputFormat() === OutputFormat::Json) {
            $this->outputFormatted(['installed' => $isInstalled, 'needsMigration' => $needsMigration]);
        } else {
            $ret = [$isInstalled ? 'installed' : 'not_installed'];
            if ($needsMigration) {
                $ret[] = 'needs_migration';
            }
            $this->echo(implode(',', $ret));
        }
        return 0;
    }
}