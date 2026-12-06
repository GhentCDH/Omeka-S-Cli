<?php
namespace OSC\Commands\Site;

use OSC\Extension\OutputFormat;

class ListPermissionsCommand extends AbstractSiteCommand
{
    public function __construct()
    {
        parent::__construct('site:list-permissions', 'List the user permissions of a site');
        $this->argument('<site>', 'Site ID or slug');
        $this->outputFormats(OutputFormat::Json, OutputFormat::Table, OutputFormat::Csv);
    }

    public function execute(string $site): void
    {
        $siteRepresentation = $this->requireSite($site);
        $permissions = $this->siteApi()->getPermissions($siteRepresentation);

        if (empty($permissions)) {
            $this->warning("Site '{$siteRepresentation->slug()}' has no user permissions.");
            $this->outputFormatted([], OutputFormat::Table);
            return;
        }

        $data = [];
        foreach ($permissions as $permission) {
            $data[] = [
                'user_id'      => $permission['user']->id(),
                'email'        => $permission['user']->email(),
                'display_name' => $permission['user']->name(),
                'role'         => $permission['role'],
            ];
        }

        $this->info("Found " . count($data) . " permission(s).");
        $this->outputFormatted($data, OutputFormat::Table);
    }
}
