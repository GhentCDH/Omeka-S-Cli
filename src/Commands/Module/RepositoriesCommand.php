<?php
namespace OSC\Commands\Module;

use OSC\Manager\Module\Manager as ModuleRepositoryManager;
use OSC\Extension\OutputFormat;

class RepositoriesCommand extends AbstractModuleCommand
{
    use FormattersTrait;

    public function __construct()
    {
        parent::__construct('module:repositories', 'List available module repositories');
        $this->outputFormats(OutputFormat::Json);
    }

    public function execute(?bool $json = false): void
    {
        $repositories = ModuleRepositoryManager::getInstance()->repositories();

        $result_array = [];
        foreach ($repositories as $repository) {
            $result_array[] = [
                'ID' => $repository->getId(),
                'Name' => $repository->getDisplayName(),
            ];
        }

        $this->outputFormatted($result_array, OutputFormat::Table);
    }
}
