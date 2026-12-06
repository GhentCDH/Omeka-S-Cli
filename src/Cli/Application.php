<?php
namespace OSC\Cli;

use Ahc\Cli\Input\Command;
use OSC\Commands\AbstractCommand;
use OSC\Manager\AbstractManager;
use Throwable;
use OSC\Helper\UrlCredentials;

class Application extends \Ahc\Cli\Application
{
    private bool $debug = false;
    private bool $quiet = false;

    public function __construct(protected string $name, protected string $version = '0.0.1', ?callable $onExit = null)    {
        parent::__construct($name, $version, $onExit);

        // set error handler
        $this->onException([$this, 'onError']);

        // data on stdout gets colour only when Colors says so (a terminal, --color)
        $this->io(new Interactor());

        // update color schema
        \Ahc\Cli\Output\Color::style('info', [
            'fg' => \Ahc\Cli\Output\Color::WHITE,
            'options' => ['bold']
        ]);
    }

    public function handle(array $argv): mixed
    {
        // parse arguments
        $this->debug = in_array('--debug', $argv, true);
        $argv = array_filter($argv, fn($arg) => $arg !== '--debug');
        // --color counts wherever it is, also after --help (and for the application's own help, which
        // has no --color option); the command's option handler still refuses an invalid value
        $colorMode = ColorMode::fromArgv($argv);
        if ($colorMode !== null) {
            Colors::setMode($colorMode);
        }

        // handle
        return parent::handle($argv);
    }

    public function doAction(Command $command): mixed
    {
        if ($command->name() === '__default__') {
            return $this->notFound();
        }

        $command->init();

        // onError() has no verbosity of its own; capture the command's so it can honour --quiet
        $this->quiet = (int) ($command->values()['verbosity'] ?? 1) < 1;

        try {
            return parent::doAction($command);
        } finally {
            $this->reportRepositoryWarnings($command);
        }
    }

    /**
     * Report repositories that could not be reached while running the command.
     */
    protected function reportRepositoryWarnings(Command $command): void
    {
        $warnings = AbstractManager::takeWarnings();
        if (!$warnings || !$command instanceof AbstractCommand) {
            return;
        }

        foreach ($warnings as $warning) {
            $command->warning($warning);
        }
    }

    protected function onError(Throwable $e, int $exitCode): void {
        // a resource was missing and the command was told to ignore it: the note (if any) was
        // already printed, verbosity-aware, by the command itself. Nothing more to say.
        if ($e instanceof \OSC\Exceptions\IgnoredNotFoundException) {
            exit(0);
        }

        // warnings and errors are messages: on stderr, like every command's messages
        $writer = Reporter::stderrWriter();
        if ($e instanceof \OSC\Exceptions\WarningException) {
            // output warnings if not quiet
            if (!$this->quiet) {
                $writer->warn(UrlCredentials::redact($e->getMessage()), true);
            }
            $exitCode = 0;
        } else {
            // output errors
            $writer->error(UrlCredentials::redact($e->getMessage()), true);
        }
        // output debug trace?
        if ($this->debug) {
            $writer->error($e->getTraceAsString(), true);
        }
        exit($exitCode);
    }
}