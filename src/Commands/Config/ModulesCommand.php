<?php
namespace OSC\Commands\Config;

use Omeka\Module\Manager as ModuleManager;
use OSC\Commands\AbstractCommand;
use OSC\Extension\OutputFormat;

class ModulesCommand extends AbstractCommand
{

    public function __construct()
    {
        parent::__construct('config:modules', 'Export list of modules');
    }

    public function defaults(): self {
        parent::defaults();
        $this->option('-i --installed', 'Export installed modules only', 'boolval', false);
        $this->option('-e --env', 'Output ENV variable', 'boolval', false);
        $this->outputFormats(OutputFormat::Json);

        return $this;
    }

    public function execute(?bool $installed = false, ?bool $env = false): void
    {
        $moduleApi = $this->moduleApi();

        $modules = $moduleApi->getModules();

        $output = [];
        foreach ($modules as $module) {
            if ($moduleApi->hasErrors($module)) {
                continue;
            }
            if ($installed && !in_array($module->getState(), [ModuleManager::STATE_ACTIVE, ModuleManager::STATE_NOT_ACTIVE], true)) {
                continue;
            }
            $output[] = ["id" => $module->getId(), "version" => $module->getDb()['version'] ?? $module->getIni()['version'], "state" => $module->getState()];
        }

        if ($env) {
            $this->echo(implode(' ', array_map(fn ($item) => "{$item['id']}:{$item['version']}", $output)));
            return;
        }
        $this->outputFormatted($output, OutputFormat::Table);
    }
}
