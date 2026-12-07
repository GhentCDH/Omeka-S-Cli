<?php
namespace OSC\Commands\Vocabulary;

use OSC\Commands\AbstractCommand;
use OSC\Manager\Vocabulary\Manager as VocabularyRepositoryManager;
use OSC\Extension\OutputFormat;

class SearchCommand extends AbstractCommand
{
    use FormattersTrait;

    public function __construct()
    {
        parent::__construct('vocabulary:search', 'Search/list available vocabularies');

        $this
            ->argument('[query]', 'Part of the vocabulary id, name or description')
            ->option('-r --repository [repositoryId]', 'Filter by repository id', 'strval')
            ->option('--refresh', 'Refresh the repository data', 'boolval', false);

        $this->outputFormats(OutputFormat::Json);
        $this->optionExtended();
    }

    public function execute(?string $query, ?bool $extended = false, ?string $repository = null): void
    {
        $manager = VocabularyRepositoryManager::getInstance();

        // refresh repositories?
        if ($this->values()['refresh'] ?? false) {
            $this->info('Refreshing vocabulary repositories', work: fn () => $manager->refreshRepositories());
        }

        // fetch results
        if ($query) {
            $vocabularyResults = $manager->search($query, $repository);
        } else {
            $vocabularyResults = $manager->list($repository);
        }

        $output = $this->formatVocabularyResults($vocabularyResults, $extended);
        if (!$output) {
            $this->warning("No vocabularies found for query '{$query}'");
        }
        $this->outputFormatted($output, OutputFormat::Table);
    }
}
