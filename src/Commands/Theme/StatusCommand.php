<?php
namespace OSC\Commands\Theme;

use OSC\Extension\OutputFormat;

class StatusCommand extends AbstractThemeCommand
{
    use FormattersTrait;

    public function __construct()
    {
        parent::__construct('theme:status', 'Get theme status');
        $this->outputFormats(OutputFormat::Json, OutputFormat::Csv);
        $this->optionExtended();
        $this->argumentThemeId();
    }

    public function execute(?string $themeId, ?bool $json = false, ?bool $extended = false): void
    {
        $theme = $this->requireTheme($themeId);

        $status = $this->formatThemeStatus($theme, $extended);
        $this->noteOfflineLatestVersions();
        $this->outputFormatted([$status], OutputFormat::Table);
    }
}
