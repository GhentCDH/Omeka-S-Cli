<?php
namespace OSC\Commands\Vocabulary;

use OSC\Source\CliSourceResolver;
use OSC\Source\LocalPath;
use OSC\Source\DocumentSourceResolver;
use OSC\Helper\Config\VocabularyConfig;
use OSC\Helper\Path;
use OSC\Extension\OutputFormat;

class CreateImportConfigCommand extends AbstractVocabularyCommand
{
    use VocabularyImporterTrait;
    public function __construct()
    {
        parent::__construct('vocabulary:create-import-config', 'Create a config file for the import command');

        $this->registerVocabularyImporterOptions($this);
        $this
            ->option('--output', 'Output the import configuration to a file')
            ->usage(
                'vocabulary:create-import-config  --source "https://schema.org/version/latest/schemaorg-current-https.rdf" --namespace-uri="https://schema.org/" --prefix="schema" --label="schema" --output ./schema-dot-org.json<eol/>'
            );
    }

    public function execute($output): void {
        // prepare config values
        $args = array_filter($this->values(), function($value) {
            return $value !== null;
        });

        // Validate and normalise into the canonical config shape (emits `source`, drops extras)
        $config = VocabularyConfig::fromArray($args);
        // a local source is written relative to the config file (or the working directory when it is
        // printed), as a config file's sources must be; URLs and gh:/gl: references as typed
        $location = CliSourceResolver::file($config->source(), $this->getCwd());
        if ($location instanceof LocalPath) {
            $folder = $output
                ? dirname(Path::normalize(Path::toAbsolutePath($output, $this->getCwd())))
                : $this->getCwd();
            $reference = DocumentSourceResolver::reference($location, $folder);
            // only when writing a file: printed, stdout must stay pure JSON
            if ($output && str_starts_with($reference, '../')) {
                $this->warning("The source is outside the config file's folder: importing it needs --root.");
            }
            $config = $config->withSource($reference);
        }
        $json = $this->output()->render($config->toArray(), OutputFormat::Json);

        if ($output) {
            Path::writeFile($output, $json, "Failed to write to file '{$output}'");
            $this->success("Config file written to '{$output}'.");
        } else {
            $this->output()->raw($json);
        }
    }
}