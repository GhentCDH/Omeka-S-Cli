<?php

namespace OSC\Commands;

use OSC\Omeka\ModuleApi;
use OSC\Omeka\SiteApi;
use OSC\Omeka\ThemeApi;
use Ahc\Cli\Application as App;
use Ahc\Cli\Input\Command;
use Ahc\Cli\Output\Writer;
use LogicException;
use OSC\Cli\Application;
use OSC\Cli\HelpWriter;
use OSC\Cli\Output;
use OSC\Cli\Reporter;
use OSC\Extension\OutputFormat;
use Exception;
use OSC\Exceptions\IgnoredNotFoundException;
use OSC\Exceptions\OmekaNeedsMigrationException;
use OSC\Exceptions\OmekaDatabaseUnreachableException;
use OSC\Exceptions\OmekaNotInstalledException;
use OSC\Helper\Offline;
use OSC\Manager\Module\Manager as ModuleRepositoryManager;
use OSC\Manager\Theme\Manager as ThemeRepositoryManager;
use OSC\Omeka\OmekaDotOrgApi;
use OSC\Omeka\OmekaInstance;
use OSC\Omeka\OmekaContext;
use Throwable;

use function Ahc\Cli\t;

abstract class AbstractCommand extends Command
{
    /** Verbosity tiers, see Reporter: what each message helper needs to be shown. */
    public const VERBOSITY_QUIET = Reporter::QUIET;
    public const VERBOSITY_OUTCOMES = Reporter::OUTCOMES;
    public const VERBOSITY_DETAIL = Reporter::DETAIL;
    public const VERBOSITY_VERBOSE = Reporter::VERBOSE;
    public const VERBOSITY_DEBUG = Reporter::DEBUG;

    protected ModuleRepositoryManager $moduleRepositoryManager;
    protected ThemeRepositoryManager $themeRepositoryManager;
    protected OmekaDotOrgApi $webApi;

    protected array $moduleDependencies = [];

    /** Whether another command runs this one in this process, see nested(). */
    private bool $isNested = false;
    private ?ModuleApi $moduleApi = null;
    private ?ThemeApi $themeApi = null;
    private ?SiteApi $siteApi = null;
    /** @var OutputFormat[] The formats outputFormats() offered */
    private array $offeredFormats = [];

    public function __construct(string $_name, string $_desc = '', bool $_allowUnknown = false, ?App $_app = null)
    {
        parent::__construct($_name, $_desc, $_allowUnknown, $_app);

        $this->moduleRepositoryManager = ModuleRepositoryManager::getInstance();
        $this->themeRepositoryManager = ThemeRepositoryManager::getInstance();
        $this->webApi = OmekaDotOrgApi::getInstance();
    }

    public function init(): void {
        // check module dependencies
        if ($this->moduleDependencies) {
            $moduleApi = new ModuleApi($this->getBootstrappedOmekaInstance());

            foreach ($this->moduleDependencies as $dependency) {
                if (!$moduleApi->isActive($dependency)) {
                    throw new \Exception("This action requires the '$dependency' module. Install/enable it before using this command.");
                }
            }
        }
    }

    /**
     * A lone '-' is an argument (by convention: standard input or output), not an option. adhocore's
     * parser takes every word that starts with '-' for an option, and refuses '-' as an unknown one.
     */
    protected function parseOptions(string $arg, ?string $nextArg = null): bool
    {
        if ($arg === '-') {
            $this->parseArgs($arg);
            return false;
        }
        return parent::parseOptions($arg, $nextArg);
    }

    public function defaults(): Command
    {
        parent::defaults();

        // adhocore's '-v, --verbosity' goes: -v, -q, --verbosity and the other options every command
        // shares are the Application's global options, taken out of argv before a command is chosen
        $this->unset('verbosity');

        return $this;
    }

    /**
     * adhocore's help, with the command's own options under "Options" and the options every command
     * shares (the Application's, -h and -V) under "Global options".
     *
     * A copy of adhocore's showDefaultHelp(), not a call to it: the parent prints all options, the legend
     * and the usage examples, then emits '_exit' (exit() in production), so nothing can follow it.
     */
    public function showDefaultHelp(): mixed
    {
        $io = $this->io();
        $app = $this->app();
        if (($logo = $this->logo()) || ($app && ($logo = $app->logo()) && $app->getDefaultCommand() === $this->name())) {
            $io->logo($logo, true);
        }
        $io->help_header(t('Command') . " {$this->name()}, " . t('version') . " {$this->_version}", true)->eol();
        $io->help_summary($this->desc(), true)->eol();
        $io->help_text(t('Usage') . ': ')->help_example("{$this->name()} " . t('[OPTIONS...] [ARGUMENTS...]'), true);

        $help = new HelpWriter($io->writer());
        $ownOptions = array_diff_key($this->allOptions(), ['help' => true, 'version' => true]);
        $help->showArgumentsHelp($this->allArguments());
        if ($app === null) {
            $help->showOptionsHelp($this->allOptions(), '', HelpWriter::legend());
        } else {
            $help->showOptionsHelp($ownOptions)->showGlobalOptionsHelp($app->globalOptions(), $this, HelpWriter::legend());
        }
        if ($this->_usage) {
            $help->showUsage($this->_usage);
        }

        return $this->emit('_exit', 0);
    }

    /**
     * The Application this command was added to (adhocore's app(), narrowed to ours).
     *
     * @throws LogicException When an adhocore application that is not ours holds the command
     */
    public function app(): ?Application
    {
        $app = parent::app();
        if ($app !== null && !$app instanceof Application) {
            throw new LogicException("Command '{$this->name()}' is added to an application that is not omeka-s-cli's.");
        }
        return $app;
    }

    /**
     * The verbosity of this run (the Application's global options).
     *
     * @throws LogicException When the command is not added to an application
     */
    public function verbosity(): int
    {
        return $this->requireApp()->verbosity();
    }

    /**
     * The --base-path given for this run, or null.
     *
     * @throws LogicException When the command is not added to an application
     */
    protected function basePath(): ?string
    {
        return $this->requireApp()->globalOptions()->value('basePath');
    }

    /**
     * Whether this run is in offline mode (--offline, OMEKA_S_CLI_OFFLINE).
     *
     * @throws LogicException When the command is not added to an application
     */
    protected function isOffline(): bool
    {
        return $this->requireApp()->globalOptions()->value('offline');
    }

    /** @throws LogicException When the command is not added to an application */
    private function requireApp(): Application
    {
        return $this->app()
            ?? throw new LogicException("Command '{$this->name()}' is not added to an application.");
    }

    /**
     * --root: the directory the files a config file (or blueprint) names must stay inside.
     *
     * @param string|null $description The help text, for commands whose file is not a config file
     */
    public function optionRoot(?string $description = null): static {
        $this->option('--root', $description ?? "Directory the files a config file names must stay inside (default: the config file's directory)");
        return $this;
    }

    public function optionExtended(): static {
        $this->option('-x --extended', 'Extended output', 'boolval', false);
        return $this;
    }

    /**
     * Report a resource the command could not find, when it was told to tolerate that.
     *
     * Rethrows the original error unless --ignore-not-found was given, so the caller only has to
     * decide what to do next, not how to word it.
     *
     * @param Throwable $notFound       The error the lookup produced
     * @param bool      $ignoreNotFound Whether the absence may be ignored
     *
     * @return void
     *
     * @throws Throwable The original error, when the absence must not be ignored
     */
    protected function skipMissing(Throwable $notFound, bool $ignoreNotFound): never
    {
        if (!$ignoreNotFound) {
            throw $notFound;
        }

        // verbosity-aware, so --quiet/--json silence the note
        $this->warning(rtrim($notFound->getMessage(), '.') . '. Nothing to do.');

        // stop the command cleanly; Application::onError() maps this to exit 0 without output
        throw new IgnoredNotFoundException();
    }

    public function optionIgnoreNotFound(string $resource = 'resource'): static {
        $this->option(
            '--ignore-not-found',
            "Do nothing if the {$resource} does not exist (default: throw an error)",
            'boolval',
            false
        );
        return $this;
    }

    public function optionDryRun(): static {
        $this->option('--dry-run', 'Report what would be done, without doing it', 'boolval', false);
        return $this;
    }

    /**
     * Whether the command was asked to report its work instead of carrying it out.
     *
     * @return bool
     */
    public function isDryRun(): bool
    {
        return (bool) ($this->values()['dryRun'] ?? false);
    }

    /**
     * Report the work a dry run would have carried out.
     *
     * @param string $message What the command would have done
     *
     * @return void
     */
    public function reportDryRun(string $message): void
    {
        $this->warning('Dry run, no changes are made.');
        $this->note($message);
    }

    /**
     * The messages of this command: verbosity-aware, on stderr. A new Reporter on each call, since
     * the command's values are only bound once it is parsed.
     */
    public function reporter(): Reporter
    {
        return new Reporter($this->messageWriter(), fn (): int => $this->verbosity(), $this->isNested());
    }

    /**
     * Mark this command as run by another command, for the rest of the process: its detail (info())
     * then needs -v, so the running command's output stays an overview.
     */
    public function nested(): static
    {
        $this->isNested = true;
        return $this;
    }

    /** Whether another command runs this one: marked with nested(), or in a child process started with --nested. */
    public function isNested(): bool
    {
        return $this->isNested || $this->requireApp()->globalOptions()->value('nested');
    }

    /** Where messages go (stderr); tests override it. */
    protected function messageWriter(): Writer
    {
        return Reporter::stderrWriter();
    }

    /**
     * Whether the command runs at (at least) the given verbosity tier.
     *
     * @param int $level One of the VERBOSITY_* tiers
     */
    public function isVerbose(int $level): bool
    {
        return $this->reporter()->isVerbose($level);
    }

    // messages: see Reporter
    /** Debug output (with $work: a step line, see Reporter::info()). Returns the result of $work. */
    public function debug(string $message, ?\Closure $work = null, string|\Closure $done = 'done'): mixed
    {
        return $this->reporter()->debug($message, $work, $done);
    }

    public function warning(string $message): void
    {
        $this->reporter()->warning($message);
    }

    /** Detail (with $work: a step line, see Reporter::info()). Returns the result of $work. */
    public function info(string $message, ?\Closure $work = null, string|\Closure $done = 'done'): mixed
    {
        return $this->reporter()->info($message, $work, $done);
    }

    public function note(string $message): void
    {
        $this->reporter()->note($message);
    }

    /** In offline mode, say once why the latest version columns of an add-on status are empty. */
    protected function noteOfflineLatestVersions(): void
    {
        if (Offline::isEnabled()) {
            $this->note('Offline: latest versions not checked.');
        }
    }

    public function section(string $title, ?string $detail = null, ?string $status = null): void
    {
        $this->reporter()->section($title, $detail, $status);
    }

    public function heading(string $title): void
    {
        $this->reporter()->heading($title);
    }

    public function success(string $message): void
    {
        $this->reporter()->success($message);
    }

    public function error(string $message): void
    {
        $this->reporter()->error($message);
    }

    /** A line of data on stdout (a version, a document), never silenced: the data twin of note(). */
    public function echo(string $text): void
    {
        $this->output()->raw($text . PHP_EOL);
    }

    /**
     * Set a parsed option/argument value from outside the command.
     *
     * The underlying set() is protected; this exposes it so an orchestrator (e.g. the blueprint
     * applier) can prime another command's inputs before invoking its execute() directly.
     *
     * @param string $name  The value key (camel-cased long option/argument name)
     * @param mixed  $value The value to set
     * @return static
     */
    public function primeValue(string $name, mixed $value): static {
        $this->set($name, $value);
        return $this;
    }

    /**
     * Another registered command, to run in this process: it has the same Application, so the same
     * global options (Omeka S base path, verbosity, ...).
     *
     * @throws Exception When the command is not registered
     */
    protected function subCommand(string $name): AbstractCommand {
        $command = $this->app()?->commands()[$name] ?? null;
        if (!$command instanceof AbstractCommand) {
            throw new Exception("Required command '{$name}' is not available.");
        }
        return $command;
    }

    /**
     * Resolve the Omeka S installation path (public wrapper around the protected resolver), so an
     * orchestrator such as the blueprint applier can read on-disk files (e.g. a module's version).
     *
     * @return string
     */
    public function resolveOmekaPath(): string {
        return $this->getOmekaPath();
    }

    /**
     * Offer data formats: each adds its flag (-j --json, -t --table, -c --csv), in the order given.
     */
    public function outputFormats(OutputFormat ...$formats): static
    {
        foreach ($formats as $format) {
            $this->offeredFormats[] = $format;
            match ($format) {
                OutputFormat::Json => $this->option('-j --json', 'Output json', 'boolval', false),
                OutputFormat::Table => $this->option('-t --table', 'Output text table', 'boolval', false),
                OutputFormat::Csv => $this->option('-c --csv', 'Output csv', 'boolval', false),
            };
        }
        return $this;
    }

    /**
     * The offered format the user chose, else $default. With several flags, json wins over table over csv.
     * Only offered formats count: an argument or option named like another format is not a format.
     */
    public function outputFormat(?OutputFormat $default = null): ?OutputFormat
    {
        $values = $this->values();
        foreach (OutputFormat::cases() as $format) {
            if (in_array($format, $this->offeredFormats, true) && ($values[$format->value] ?? false)) {
                return $format;
            }
        }
        return $default;
    }

    /** Print data in the format the user chose, else $default (see Output::formatted()). */
    public function outputFormatted(mixed $data, OutputFormat $default = OutputFormat::Json): void
    {
        $this->output()->formatted($data, $default);
    }

    /** Data output (stdout), in the format the user chose. */
    protected function output(): Output
    {
        return new Output($this->dataWriter(), fn (): ?OutputFormat => $this->outputFormat());
    }

    /** Where data goes (stdout); tests override it. */
    protected function dataWriter(): Writer
    {
        return $this->io()->writer();
    }

    /**
     * Where this run's Omeka S is: the Application's context, shared with the other commands of the run.
     *
     * @throws LogicException When the command is not added to an application
     */
    protected function omekaContext(): OmekaContext {
        return $this->requireApp()->omekaContext();
    }

    /**
     * Whether an Omeka S instance is available, so a command can decide if loading the instance /
     * reading its version is worthwhile. Does not bootstrap Omeka.
     *
     * Soft only for auto-detection: when no --base-path is given it returns false if the current
     * directory is not inside an instance. An explicit but invalid --base-path still throws (that is a
     * deliberate user error).
     *
     * @throws Exception When an explicit --base-path is given but is invalid
     */
    public function hasOmekaInstance(): bool {
        return $this->omekaContext()->isAvailable();
    }

    protected function getOmekaPath(): string {
        return $this->omekaContext()->path();
    }

    /**
     * The running Omeka S, ready to work on: installed, no database migrations pending, with the identity of an
     * active global administrator ({@see OmekaContext::readyInstance()}, which extension commands get too), so
     * no command works on a half-migrated database; only core:migrate takes omekaContext()->installedInstance().
     *
     * @throws OmekaNotInstalledException        When Omeka S is not installed
     * @throws OmekaDatabaseUnreachableException When its database can't be reached
     * @throws OmekaNeedsMigrationException      When database migrations are pending
     */
    public function getOmekaInstance(): OmekaInstance {
        return $this->omekaContext()->readyInstance();
    }

    /** The running Omeka S, installed or not (core:status, core:install, ...). */
    public function getBootstrappedOmekaInstance(): OmekaInstance {
        return $this->omekaContext()->bootstrappedInstance();
    }

    /** This command's module API, made once: a reload and the reads after it go through the same object. */
    protected function moduleApi(): ModuleApi
    {
        return $this->moduleApi ??= new ModuleApi($this->getOmekaInstance());
    }

    /** This command's theme API, made once: a reload and the reads after it go through the same object. */
    protected function themeApi(): ThemeApi
    {
        return $this->themeApi ??= new ThemeApi($this->getOmekaInstance());
    }

    /** This command's site API, made once: a reload and the reads after it go through the same object. */
    protected function siteApi(): SiteApi
    {
        return $this->siteApi ??= new SiteApi($this->getOmekaInstance());
    }

    protected function ensureOmekaInstance(): void {
        $this->getOmekaInstance();
    }

    /**
     * Run another omeka-s-cli command in a new process.
     *
     * PHP loads a class only once per process, so the Module class of every active module stays
     * in memory exactly as it was when Omeka S was bootstrapped. Once module files have been
     * replaced on disc, that stale class can no longer be refreshed: re-bootstrapping does not
     * help, because 'require_once' on an already included path is a no-op and redeclaring the
     * class would be a fatal error. Work that has to see the new files must therefore run in a
     * new process.
     *
     * The global options of this run are passed on (the resolved base path included), so the child
     * works on the same Omeka S instance and produces output at the same tier.
     *
     * @param string[]             $arguments       Command name and its arguments, e.g. ['module:upgrade', 'Common']
     * @param array<string, mixed> $globalOverrides Global option values to use instead, by name (e.g. ['nested' => true])
     * @return int The exit code of the child process
     * @throws Exception If the omeka-s-cli entry point can not be determined
     */
    public function runInNewProcess(array $arguments, array $globalOverrides = []): int
    {
        // running from a phar: Phar::running() is the only reliable path to the entry point
        $entryPoint = \Phar::running(false);
        if ($entryPoint === '') {
            $entryPoint = realpath($_SERVER['argv'][0] ?? '') ?: '';
        }
        if ($entryPoint === '') {
            throw new Exception("Could not determine the omeka-s-cli entry point to run '{$arguments[0]}'.");
        }

        $command = implode(' ', array_map(
            'escapeshellarg',
            [PHP_BINARY, $entryPoint, ...$this->childProcessArguments($arguments, $globalOverrides)]
        ));

        $this->debug("Running in a new process: {$command}");

        $exitCode = 0;
        passthru($command, $exitCode);

        return $exitCode;
    }

    /**
     * The command line of a child process: the command and its arguments, then this run's global options
     * (an Auto --color is not passed: the child decides for itself on the same, inherited, streams).
     *
     * @param string[]             $arguments
     * @param array<string, mixed> $globalOverrides
     * @return string[]
     */
    protected function childProcessArguments(array $arguments, array $globalOverrides = []): array
    {
        $globals = $this->requireApp()->globalOptions()
            ->arguments(['basePath' => $this->getOmekaPath(), ...$globalOverrides]);
        return [...$arguments, ...$globals];
    }

    protected function getOmekaVersion(): string {
        $version = $this->omekaContext()->version();
        if ($version === null) {
            throw new Exception("Could not read the Omeka S version from {$this->getOmekaPath()}/application/Module.php.");
        }
        return $version;
    }

    protected function getModuleRepositoryManager(): ModuleRepositoryManager {
        return $this->moduleRepositoryManager;
    }

    protected function getThemeRepositoryManager(): ThemeRepositoryManager {
        return $this->themeRepositoryManager;
    }

    /** Whether $dir has the files and folders of an Omeka S installation. */
    public function isOmekaDir($dir): bool
    {
        return OmekaContext::isOmekaDir($dir);
    }

    /**
     * Where the run started: a relative path on the command line is relative to it.
     *
     * @throws LogicException When the command is not added to an application
     */
    protected function getCwd(): string
    {
        return $this->requireApp()->workingDirectory();
    }
}
