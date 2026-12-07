<?php
namespace OSC\Commands\User;

use Omeka\Api\Representation\UserRepresentation;
use OSC\Extension\OutputFormat;

class ListCommand extends AbstractUserCommand
{
    public function __construct()
    {
        parent::__construct('user:list', 'List all users');
        $this->outputFormats(OutputFormat::Json, OutputFormat::Table, OutputFormat::Csv);
    }

    public function execute(): void
    {
        $api = $this->getOmekaInstance()->getApi();

        /** @var UserRepresentation[] $users */
        $users = $api->search('users', [])->getContent();

        if (empty($users)) {
            $this->warning("No users found.");
            $this->outputFormatted([], OutputFormat::Table);
            return;
        }

        $data = [];
        foreach ($users as $user) {
            $data[] = [
                'id'           => $user->id(),
                'display_name' => $user->name(),
                'email'        => $user->email(),
                'is_active'    => $user->isActive(),
                'role'         => $user->role(),
            ];
        }

        $this->info("Found " . count($data) . " user(s).");
        $this->outputFormatted($data, OutputFormat::Table);
    }
}
