<?php
namespace OSC\Commands\Vocabulary;

use Omeka\Api\Representation\VocabularyRepresentation;
use OSC\Extension\OutputFormat;

class ListCommand extends AbstractVocabularyCommand
{
    public function __construct()
    {
        parent::__construct('vocabulary:list', 'List vocabularies');
        $this->outputFormats(OutputFormat::Json);
    }

    public function execute(): void
    {
        // Get Omeka instance and API
        $omekaInstance = $this->getBootstrappedOmekaInstance();
        $api = $omekaInstance->getApi();

        // Prepare query parameters
        $params = [];

        // Fetch resource templates via API
        $response = $api->search('vocabularies', $params);
        /** @var VocabularyRepresentation[] $vocabularies */
        $vocabularies = $response->getContent();

        if (empty($vocabularies)) {
            $this->warning('No vocabularies found.');
            $this->outputFormatted([], OutputFormat::Table);
            return;
        }

        // Prepare data for output
        $data = [];
        foreach ($vocabularies as $vocabulary) {
            $data[] = [
                'id' => $vocabulary->id(),
                'label' => $vocabulary->label(),
                'prefix' => $vocabulary->prefix(),
                'namespaceUri' => $vocabulary->namespaceUri(),
                'propertyCount' => $vocabulary->propertyCount(),
                'resourcesClassCount' => $vocabulary->resourceClassCount(),
                'owner' => $vocabulary->owner() ? $vocabulary->owner()->email() : 'system',
            ];
        }

        $this->outputFormatted($data, OutputFormat::Table);
    }
}