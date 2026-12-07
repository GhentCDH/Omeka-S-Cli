<?php
namespace OSC\Commands\Module;

use OSC\Extension\OutputFormat;

class StatusCommand extends AbstractModuleCommand
{
    use FormattersTrait;

    public function __construct()
    {
        parent::__construct('module:status', 'Get module status');
        $this->outputFormats(OutputFormat::Json, OutputFormat::Csv);
        $this->optionExtended();
        $this->argumentModuleId();
    }

    public function execute(?string $moduleId, ?bool $json = false, ?bool $extended = false): void
    {
        $format = $this->outputFormat(OutputFormat::Table);

        $module = $this->requireModule($moduleId);

        $moduleInfo = $this->formatModuleStatus($module, $extended);
        if ($format === OutputFormat::Table) {
            $moduleInfo['updateAvailable'] = $moduleInfo['updateAvailable'] ? 'yes' : $moduleInfo['updateAvailable'];
        }
        $this->noteOfflineLatestVersions();
        $this->outputFormatted([$moduleInfo], $format);
    }
}
