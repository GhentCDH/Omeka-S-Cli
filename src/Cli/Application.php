<?php
namespace OSC\Cli;

use Ahc\Cli\Input\Command;
use Ahc\Cli\Output\Writer;
use InvalidArgumentException;
use LogicException;
use OSC\Cli\Extension\DiscoveredExtensions;
use OSC\Cli\Extension\ExtensionDiscovery;
use OSC\Cli\Extension\ExtensionLoader;
use OSC\Commands\AbstractCommand;
use OSC\Helper\Offline;
use OSC\Omeka\OmekaContext;
use OSC\Omeka\OmekaInstanceFactory;
use OSC\Manager\AbstractManager;
use Throwable;
use OSC\Helper\UrlCredentials;

use function Ahc\Cli\t;

class Application extends \Ahc\Cli\Application
{
    /** The options every command shares: declared here, taken out of argv before a command is chosen. */
    private GlobalOptions $globalOptions;

    /** What loading this run's extension commands gave; null until they are loaded. */
    private ?DiscoveredExtensions $extensions = null;

    /** Where the run started: a relative path on the command line, and the search for Omeka S, start here. */
    private string $workingDirectory;

    /** Where this run's Omeka S is; made on first use. */
    private ?OmekaContext $omekaContext = null;

    /**
     * @param string|null $workingDirectory Where the run started (the entry point captures it before anything
     *                                      can change it); default the current one
     */
    public function __construct(
        protected string $name,
        protected string $version = '0.0.1',
        ?callable $onExit = null,
        ?string $workingDirectory = null,
    ) {
        $this->workingDirectory = $workingDirectory ?? getcwd();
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
                '--skip-extensions',
                'Do not load commands from Omeka S modules',
                env: ExtensionLoader::SKIP_ENV,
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
        try {
            $this->globalOptions->assertFlagsFree($command);
        } catch (InvalidArgumentException $e) {
            throw new LogicException("Command '{$command->name()}' is refused: {$e->getMessage()}.", 0, $e);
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

        if ($this->isExtensionName($rest[1] ?? null)) {
            $this->addExtensionCommands();
            $this->reportExtensionWarnings();
        }

        return parent::handle($rest);
    }

    /** Pass the global options that are process-wide policies on to their holders. */
    private function applyProcessSettings(): void
    {
        Colors::setMode(ColorMode::from($this->globalOptions->value('color')));
        Offline::setEnabled($this->globalOptions->value('offline'));
    }

    /**
     * Whether $name may be an extension command's: not a built-in command or alias, and a name an
     * extension command can have. When it can't, the reason is not shown: a typo of a built-in stays a
     * plain "not found".
     */
    private function isExtensionName(?string $name): bool
    {
        if ($name === null || isset($this->commands[$name]) || isset($this->aliases[$name])) {
            return false;
        }
        try {
            ExtensionDiscovery::assertExtensionName($name, array_keys($this->commands()));
        } catch (InvalidArgumentException) {
            return false;
        }
        return true;
    }

    /**
     * Add the extension commands of this run's Omeka S, once. Nothing happens with --skip-extensions:
     * Omeka S is not even looked for. Its warnings are left for the caller to report when it suits it.
     */
    private function addExtensionCommands(): void
    {
        if ($this->extensions !== null || $this->globalOptions->value('skipExtensions')) {
            return;
        }
        $loader = $this->newExtensionLoader();
        $this->extensions = $loader->load(array_keys($this->commands()), $this->globalOptions);
        foreach ($this->extensions->commands() as $command) {
            $this->add($command);
        }
    }

    /** The warnings about the extension commands left out, on stderr at this run's verbosity. */
    private function reportExtensionWarnings(): void
    {
        $reporter = $this->reporter();
        foreach ($this->extensions?->warnings() ?? [] as $warning) {
            $reporter->warning($warning);
        }
    }

    /** The loader of this run's extension commands, on this run's Omeka S. */
    protected function newExtensionLoader(): ExtensionLoader
    {
        return new ExtensionLoader($this->omekaContext(), ExtensionDiscovery::withInstalledApiVersion());
    }

    /** Where the run started. */
    public function workingDirectory(): string
    {
        return $this->workingDirectory;
    }

    /**
     * Where this run's Omeka S is (the --base-path, else the search from the working directory): one for
     * the run, shared by every command and the extension loader, so Omeka S is found and started once.
     */
    public function omekaContext(): OmekaContext
    {
        return $this->omekaContext ??= $this->newOmekaContext();
    }

    /** The context of this run, made once by omekaContext(); tests override it. */
    protected function newOmekaContext(): OmekaContext
    {
        return new OmekaContext(
            $this->globalOptions->value('basePath'),
            $this->workingDirectory,
            new OmekaInstanceFactory(),
            $this->reporter(),
        );
    }

    /** The Application's own messages (on stderr, at this run's verbosity). */
    public function reporter(): Reporter
    {
        return new Reporter($this->messageWriter(), fn (): int => $this->verbosity());
    }

    /** Where the Application's own messages go (stderr); tests override it. */
    protected function messageWriter(): Writer
    {
        return Reporter::stderrWriter();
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

    /** adhocore's "Command … not found", then why, when it may be an extension command that is left out. */
    protected function notFound(): mixed
    {
        $name = $this->argv[1];
        $this->outputHelper()->showCommandNotFound($name, array_keys($this->commands() + $this->aliases));
        foreach ($this->notFoundReasons($name) as $line) {
            $this->messageWriter()->write(UrlCredentials::redact($line), true);
        }
        $failure = $this->extensions?->failure();
        if ($failure !== null && $this->globalOptions->value('debug')) {
            $this->messageWriter()->write(UrlCredentials::redact($failure->getTraceAsString()), true);
        }

        return ($this->onExit)(127);
    }

    /** @return string[] */
    private function notFoundReasons(string $name): array
    {
        if (!$this->isExtensionName($name)) {
            return [];
        }
        if ($this->globalOptions->value('skipExtensions')) {
            $option = $this->globalOptions->option('skipExtensions');
            return ["Extension commands are off ({$option->long()} or {$option->env()})."];
        }
        return $this->extensions?->notFoundReasons($name) ?? [];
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

    /**
     * The command list (with the extension commands, best effort: when they can't be loaded, the built-in
     * list), then the global options once, then the warnings about extension commands left out.
     */
    public function showDefaultHelp(): mixed
    {
        $this->addExtensionCommands();
        $writer = $this->io()->writer();
        if ($this->logo) {
            $writer->logo($this->logo, true);
        }
        $this->outputHelper()
            ->showCommandsHelp($this->commands(), "{$this->name}, " . t('version') . " {$this->version}")
            ->showGlobalOptionsHelp($this->globalOptions, $this->commands['__default__'], t('Run `<command> --help` for specific help'));
        $this->reportExtensionWarnings();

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
        $writer = $this->messageWriter();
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
