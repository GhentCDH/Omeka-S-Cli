<?php
namespace OSC\Cli;

use Ahc\Cli\Input\Command;
use InvalidArgumentException;
use LogicException;
use OSC\Commands\AbstractCommand;
use OSC\Helper\Offline;
use OSC\Manager\AbstractManager;
use Throwable;
use OSC\Helper\UrlCredentials;

use function Ahc\Cli\t;

class Application extends \Ahc\Cli\Application
{
    /** The options every command shares: declared here, taken out of argv before a command is chosen. */
    private GlobalOptions $globalOptions;

    public function __construct(protected string $name, protected string $version = '0.0.1', ?callable $onExit = null)    {
        // before the parent adds its default command, which keeps adhocore's own (unreachable) -v
        $this->globalOptions = new GlobalOptions();
        parent::__construct($name, $version, $onExit);
        $this->declareGlobalOptions();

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

    /** omeka-s-cli's own global options, in the order help lists them. */
    protected function declareGlobalOptions(): void
    {
        $this
            ->globalOption('-b --base-path <path>', 'Base path to Omeka S installation')
            ->globalOption(
                '--color <when>',
                'When to use colours: auto (default: when writing to a terminal, unless NO_COLOR is set), always or never',
                default: ColorMode::Auto->value,
                filter: fn (string $value): string => ColorMode::fromOption($value)->value,
            )
            ->globalOption('--debug', 'Show the stack trace of an error')
            ->globalOption(
                '--offline',
                'Do not contact the module/theme repositories or the Omeka version API',
                env: Offline::ENV,
            )
            ->globalOption(
                '--verbosity <level>',
                'Verbosity level (0 quiet, 1 outcomes, 2 detail, 3 verbose, 4 debug)',
                default: Reporter::DETAIL,
                filter: fn (string $value): int => (int) $value,
            )
            ->globalOption('-q --quiet', 'Only errors (wins over -v and --verbosity)')
            ->globalOption(
                '-v --verbose',
                'Show more: -v also the detail of sub-commands, -vv also debug messages',
                isRepeatable: true,
            )
            ->globalOption('--nested', 'Run as a sub-command of another command', isHidden: true);
    }

    /** Declare an option every command shares, as a command declares its own with option(). */
    public function globalOption(
        string $spec,
        string $description,
        ?string $env = null,
        mixed $default = null,
        ?\Closure $filter = null,
        bool $isRepeatable = false,
        bool $isHidden = false,
    ): static {
        $this->globalOptions->add(new GlobalOption($spec, $description, $env, $default, $filter, $isRepeatable, $isHidden));
        return $this;
    }

    public function globalOptions(): GlobalOptions
    {
        return $this->globalOptions;
    }

    /** The verbosity of this run: quiet with -q, else --verbosity plus one for each -v, within quiet..debug. */
    public function verbosity(): int
    {
        if ($this->globalOptions->value('quiet')) {
            return Reporter::QUIET;
        }
        $level = $this->globalOptions->value('verbosity') + $this->globalOptions->value('verbose');
        return max(Reporter::QUIET, min(Reporter::DEBUG, $level));
    }

    /**
     * @throws LogicException For a command that declares a flag of a global option
     */
    public function add(Command $command, string $alias = '', bool $default = false): self
    {
        $globalFlags = $this->globalOptions->flags();
        foreach ($command->allOptions() as $option) {
            foreach ([$option->short(), $option->long()] as $flag) {
                if (in_array($flag, $globalFlags, true)) {
                    throw new LogicException("Command '{$command->name()}' declares {$flag}, a global option.");
                }
            }
        }
        return parent::add($command, $alias, $default);
    }

    public function handle(array $argv): mixed
    {
        // the global options first, wherever they are (also before the command name, after --help)
        try {
            $rest = $this->globalOptions->parse($argv);
        } catch (InvalidArgumentException $e) {
            return ($this->onExit)($this->report($e, 255));
        }
        $this->applyProcessSettings();

        return parent::handle($rest);
    }

    /** Pass the global options that are process-wide policies on to their holders. */
    private function applyProcessSettings(): void
    {
        Colors::setMode(ColorMode::from($this->globalOptions->value('color')));
        Offline::setEnabled($this->globalOptions->value('offline'));
    }

    public function doAction(Command $command): mixed
    {
        if ($command->name() === '__default__') {
            return $this->notFound();
        }

        $command->init();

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

    /** The command list, then the global options once. */
    public function showDefaultHelp(): mixed
    {
        $writer = $this->io()->writer();
        if ($this->logo) {
            $writer->logo($this->logo, true);
        }
        $this->outputHelper()
            ->showCommandsHelp($this->commands(), "{$this->name}, " . t('version') . " {$this->version}")
            ->showGlobalOptionsHelp($this->globalOptions, $this->commands['__default__'], t('Run `<command> --help` for specific help'));

        return ($this->onExit)();
    }

    protected function outputHelper(): HelpWriter
    {
        return new HelpWriter($this->io()->writer());
    }

    protected function onError(Throwable $e, int $exitCode): void {
        // a resource was missing and the command was told to ignore it: the note (if any) was
        // already printed, verbosity-aware, by the command itself. Nothing more to say.
        if ($e instanceof \OSC\Exceptions\IgnoredNotFoundException) {
            exit(0);
        }

        exit($this->report($e, $exitCode));
    }

    /**
     * Print an error, or a warning unless quiet, on stderr like every command's messages; with --debug
     * also the trace.
     *
     * @return int The exit code: 0 for a warning, else $exitCode
     */
    private function report(Throwable $e, int $exitCode): int
    {
        $writer = Reporter::stderrWriter();
        if ($e instanceof \OSC\Exceptions\WarningException) {
            if ($this->verbosity() >= Reporter::OUTCOMES) {
                $writer->warn(UrlCredentials::redact($e->getMessage()), true);
            }
            $exitCode = 0;
        } else {
            $writer->error(UrlCredentials::redact($e->getMessage()), true);
        }
        if ($this->globalOptions->value('debug')) {
            $writer->error($e->getTraceAsString(), true);
        }
        return $exitCode;
    }
}
