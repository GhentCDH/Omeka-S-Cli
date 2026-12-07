<?php
namespace OSC\Commands\ResourceTemplates;

use Omeka\Api\Representation\ResourceTemplateRepresentation;
use OSC\Commands\AbstractCommand;
use OSC\Extension\OutputFormat;

class ListCommand extends AbstractCommand
{
    public function __construct()
    {
        parent::__construct('resource-template:list', 'List available resource templates');
        $this->outputFormats(OutputFormat::Json, OutputFormat::Csv);
    }

    public function execute(): void
    {
        // Get Omeka instance and API
        $omekaInstance = $this->getBootstrappedOmekaInstance();
        $api = $omekaInstance->getServiceManager()->get('Omeka\ApiManager');

        // Prepare query parameters
        $params = [];

        // Fetch resource templates via API
        $response = $api->search('resource_templates', $params);
        /** @var ResourceTemplateRepresentation[] $resourceTemplates */
        $resourceTemplates = $response->getContent();

        if (empty($resourceTemplates)) {
            $this->warning('No resource templates found.');
            $this->outputFormatted([], OutputFormat::Table);
            return;
        }

        // Prepare data for output
        $data = [];
        foreach ($resourceTemplates as $template) {
            $data[] = [
                'id' => $template->id(),
                'label' => $template->label(),
                'class' => $template->resourceClass() ? $template->resourceClass()->label() : 'N/A',
                'propertyCount' => count($template->resourceTemplateProperties()),
                'itemCount' => $template->itemCount(),
                'owner' => $template->owner() ? $template->owner()->name() : 'N/A',
            ];
        }

        $this->outputFormatted($data, OutputFormat::Table);
    }
}