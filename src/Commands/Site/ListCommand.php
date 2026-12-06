<?php
namespace OSC\Commands\Site;

use OSC\Extension\OutputFormat;

class ListCommand extends AbstractSiteCommand
{
    public function __construct()
    {
        parent::__construct('site:list', 'List all sites');
        $this->outputFormats(OutputFormat::Json, OutputFormat::Table, OutputFormat::Csv);
    }

    public function execute(): void
    {
        $siteApi = $this->siteApi();

        // get sites
        $sites = $siteApi->getSites();
        if (empty($sites)) {
            $this->warning("No sites found.");
            $this->outputFormatted([], OutputFormat::Table);
            return;
        }

        // get default site ID
        $defaultSiteId = $siteApi->getDefaultSiteId();

        // prepare data for output
        $data = [];
        foreach ($sites as $site) {
            $data[] = $this->siteRow($site, $defaultSiteId);
        }

        // output
        $this->info("Found " . count($data) . " site(s).");
        $this->outputFormatted($data, OutputFormat::Table);
    }
}
