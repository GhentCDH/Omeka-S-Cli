<?php
namespace OSC\Commands\CustomVocabulary;

use OSC\Extension\OutputFormat;

class ListCommand extends AbstractCustomVocabularyCommand
{
    public function __construct()
    {
        parent::__construct('custom-vocabulary:list', 'List available custom vocabularies');
        $this->outputFormats(OutputFormat::Json, OutputFormat::Csv);
    }

    public function execute(): void
    {
        $format = $this->outputFormat(OutputFormat::Table);

        // Get Omeka instance and API
        $api = $this->getBootstrappedOmekaInstance()->getApi();

        // Get vocabularies
        $vocabularies = $api->search('custom_vocabs')->getContent();
        if (empty($vocabularies)) {
            if ($format === OutputFormat::Table) {
                $this->info('No custom vocabularies found.');
                return;
            }
        }

        // Prepare data for output
        $data = [];
        foreach ($vocabularies as $vocabulary) {
            $data[] = [
                'id' => $vocabulary->id(),
                'label' => $vocabulary->label(),
                'lang' => $vocabulary->lang(),
                'type' => $vocabulary->type(),
                'owner' => $vocabulary->owner() ? $vocabulary->owner()->name() : 'N/A',
            ];
        }

        $this->outputFormatted($data, $format);
    }
}