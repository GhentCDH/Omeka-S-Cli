<?php
namespace OSC\Commands\Config;

use OSC\Commands\AbstractCommand;
use OSC\Extension\OutputFormat;

class ThemesCommand extends AbstractCommand
{

    public function __construct()
    {
        parent::__construct('config:themes', 'Export list of themes');
    }

    public function defaults(): self {
        parent::defaults();
        $this->option('-a --active', 'Export active themes only', 'boolval', false);
        $this->option('-e --env', 'Output ENV variable', 'boolval', false);
        $this->outputFormats(OutputFormat::Json);

        return $this;
    }

    public function execute(?bool $active = false, ?bool $env = false): void
    {
        $themeApi = $this->themeApi();

        $themes = $themeApi->getThemes();

        $output = [];
        foreach ($themes as $theme) {
            if ($themeApi->hasErrors($theme)) {
                continue;
            }
            $themeActive = $themeApi->isActiveOnSite($theme);
            if ($active && !$themeActive) {
                continue;
            }
            $output[] = ["id" => $theme->getId(), "version" => $theme->getIni()['version'], "active" => $themeActive];
        }

        if ($env) {
            $this->echo(implode(' ', array_map(fn ($item) => "{$item['id']}:{$item['version']}", $output)));
            return;
        }
        $this->outputFormatted($output, OutputFormat::Table);
    }
}
