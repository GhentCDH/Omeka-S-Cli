<?php

namespace OSC\Commands;

use OSC\Omeka\ModuleApi;
use OSC\Omeka\SiteApi;
use OSC\Omeka\ThemeApi;
use Ahc\Cli\Application as App;
use Ahc\Cli\Input\Command;
use Ahc\Cli\Output\Writer;
use OSC\Cli\ColorMode;
use OSC\Cli\Colors;
use OSC\Cli\Output;
use OSC\Cli\Reporter;
use OSC\Extension\OutputFormat;
use Exception;
use OSC\Exceptions\IgnoredNotFoundException;
use OSC\Helper\Offline;
use OSC\Manager\Module\Manager as ModuleRepositoryManager;
use OSC\Manager\Theme\Manager as ThemeRepositoryManager;
use OSC\Omeka\OmekaDotOrgApi;
use OSC\Omeka\OmekaInstance;
use OSC\Omeka\OmekaContext;
use Throwable;

abstract class AbstractCommand extends Command
{
    /**
     * Verbosity tiers: what each message helper needs to be shown.
     *
     * - quiet:    nothing but errors
     * - outcomes: errors, warnings, outcomes (ok) and structural notes/sections
     * - detail:   also the info detail (why/where: selected versions, download urls, ...)
     * - debug:    also debug output
     */
    public const VERBOSITY_QUIET = Reporter::QUIET;
    public const VERBOSITY_OUTCOMES = Reporter::OUTCOMES;
    public const VERBOSITY_DETAIL = Reporter::DETAIL;
    public const VERBOSITY_DEBUG = Reporter::DEBUG;

    /** The verbosity a command runs at without --quiet / -v / --verbosity. */
    protected const DEFAULT_VERBOSITY = self::VERBOSITY_DETAIL;

    protected ModuleRepositoryManager $moduleRepositoryManager;
    protected ThemeRepositoryManager $themeRepositoryManager;
    protected OmekaDotOrgApi $webApi;

    protected array $moduleDependencies = [];

    private ?OmekaContext $omekaContext = null;
    private ?ModuleApi $moduleApi = null;
    private ?ThemeApi $themeApi = null;
    private ?SiteApi $siteApi = null;
    private ?string $omekaContextBasePath = null;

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

    public function defaults(): Command
    {
        parent::defaults();

        // verbosity: replace the library's '-v, --verbosity' flag by an incrementing '-v --verbose'
        // and an exact '--verbosity <level>' (used to pass the level on to child processes)
        $this->unset('verbosity');
        $this->option('-v --verbose', 'Increase verbosity (repeatable, e.g. -vv)')->on(
            fn () => $this->set('verbosity', ($this->values()['verbosity'] ?? static::DEFAULT_VERBOSITY) + 1) && false
        );
        // the no-op handler replaces the library's incrementing 'verbosity' handler (unset() keeps
        // events), so the given level is stored as is
        $this->option('--verbosity', 'Verbosity level (0 quiet, 1 outcomes, 2 detail, 3 debug)', 'intval')
            ->on(fn () => null);
        $this->set('verbosity', static::DEFAULT_VERBOSITY);

        // add omeka base-path option
        $this->option('-b --base-path', 'Base path to Omeka S installation', 'strval');
        $this->option('-q --quiet', 'Suppress info and warning messages', 'boolval')->on([$this, 'beQuiet']);
        $this->option(
            '--offline',
            'Do not contact the module/theme repositories or the Omeka version API (also: ' . Offline::ENV . '=1)',
            'boolval'
        )->on(fn () => Offline::enable());
        // no '<when>': adhocore makes a '<…>' option mandatory (and without a short flag reads a
        // placeholder as the long name). The handler gets the raw value (null when it is missing, refused
        // too); the filter checks it again for the stored value
        $this->option(
            '--color',
            'When to use colours: auto (default: when writing to a terminal, unless NO_COLOR is set), always or never',
            fn ($value) => ColorMode::fromOption($value)->value
        )->on(fn ($value) => Colors::setMode(ColorMode::fromOption($value)));

        return $this;
    }

    public function optionEnv(): static {
        $this->option('-e --env', 'Output ENV variable', 'boolval', false);
        return $this;
    }

    public function optionTable(): static {
        $this->option('-t --table', 'Output text table', 'boolval', false);
        return $this;
    }

    public function optionJson(): static {
        $this->option('-j --json', 'Output json', 'boolval', false);
        return $this;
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

    public function optionCSV(): static {
        $this->option('-c --csv', 'Output csv', 'boolval', false);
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

    public function getOutputFormat($defaultFormat = null) {
        $values = $this->values();
        $supportedFormats = ['json', 'table', 'env', 'csv'];

        $format = $defaultFormat;
        foreach($supportedFormats as $supportedFormat) {
            if ($values[$supportedFormat] ?? null) {
                $format = $supportedFormat;
                break;
            }
        }

        return $format;
    }

    /**
     * The messages of this command: verbosity-aware, on stderr. A new Reporter on each call, since
     * the command's values are only bound once it is parsed.
     */
    public function reporter(): Reporter
    {
        return new Reporter(
            $this->messageWriter(),
            fn (): int => (int) ($this->values()['verbosity'] ?? static::DEFAULT_VERBOSITY)
        );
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

    public function beQuiet(): void {
        $this->set('verbosity', self::VERBOSITY_QUIET);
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
     * Another registered command, to run in this process on the same Omeka S at the same verbosity:
     * its --base-path and verbosity are primed with this command's, since each command resolves
     * Omeka S from its own values.
     *
     * @throws Exception When the command is not registered
     */
    protected function subCommand(string $name): AbstractCommand {
        $command = $this->app()?->commands()[$name] ?? null;
        if (!$command instanceof AbstractCommand) {
            throw new Exception("Required command '{$name}' is not available.");
        }
        return $command
            ->primeValue('verbosity', $this->reporter()->level())
            ->primeValue('basePath', $this->getOmekaPath());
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
            match ($format) {
                OutputFormat::Json => $this->option('-j --json', 'Output json', 'boolval', false),
                OutputFormat::Table => $this->option('-t --table', 'Output text table', 'boolval', false),
                OutputFormat::Csv => $this->option('-c --csv', 'Output csv', 'boolval', false),
            };
        }
        return $this;
    }

    /** The format the user chose (the first given of -j, -t, -c), else $default. */
    public function outputFormat(?OutputFormat $default = null): ?OutputFormat
    {
        $values = $this->values();
        foreach (OutputFormat::cases() as $format) {
            if ($values[$format->value] ?? false) {
                return $format;
            }
        }
        return $default;
    }

    /**
     * Print data in the format the user chose, else $default (see Output::formatted()).
     *
     * A string format ('json', 'table', 'csv'; null for JSON) is printed as is, whatever the user chose:
     * the callers that still pass one chose it with getOutputFormat() already.
     */
    public function outputFormatted(mixed $data, OutputFormat|string|null $default = OutputFormat::Json): void
    {
        if ($default instanceof OutputFormat) {
            $this->output()->formatted($data, $default);
            return;
        }
        $output = $this->output();
        $output->raw($output->render($data, OutputFormat::from($default ?? OutputFormat::Json->value)));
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
     * Where this command's Omeka S is: built from its --base-path value and the working directory, and
     * built again when the --base-path value changes (an orchestrator may prime another one).
     */
    protected function omekaContext(): OmekaContext {
        $basePath = $this->values()['basePath'] ?? null;
        if ($this->omekaContext === null || $this->omekaContextBasePath !== $basePath) {
            $this->omekaContext = new OmekaContext($basePath, $this->getCwd(), $this->reporter());
            $this->omekaContextBasePath = $basePath;
        }
        return $this->omekaContext;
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

    /** The running Omeka S: installed, with the identity of an active global administrator. */
    public function getOmekaInstance(): OmekaInstance {
        return $this->omekaContext()->installedInstance();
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
     * The current base path and exact verbosity level are passed on, so the child works on the
     * same Omeka S instance and produces output at the same tier.
     *
     * @param string[] $arguments Command name and its arguments, e.g. ['module:upgrade', 'Common']
     * @return int The exit code of the child process
     * @throws Exception If the omeka-s-cli entry point can not be determined
     */
    public function runInNewProcess(array $arguments): int
    {
        // running from a phar: Phar::running() is the only reliable path to the entry point
        $entryPoint = \Phar::running(false);
        if ($entryPoint === '') {
            $entryPoint = realpath($_SERVER['argv'][0] ?? '') ?: '';
        }
        if ($entryPoint === '') {
            throw new Exception("Could not determine the omeka-s-cli entry point to run '{$arguments[0]}'.");
        }

        $verbosity = (int) ($this->values()['verbosity'] ?? static::DEFAULT_VERBOSITY);
        $arguments = [...$arguments, '--base-path', $this->getOmekaPath(), '--verbosity', (string) $verbosity];
        if (in_array('--debug', $_SERVER['argv'] ?? [], true)) {
            $arguments[] = '--debug';
        }
        // an Auto child decides for itself, on the same (inherited) streams
        if (Colors::mode() !== ColorMode::Auto) {
            $arguments = [...$arguments, '--color', Colors::mode()->value];
        }

        $command = implode(' ', array_map(
            'escapeshellarg',
            [PHP_BINARY, $entryPoint, ...$arguments]
        ));

        $this->debug("Running in a new process: {$command}");

        $exitCode = 0;
        passthru($command, $exitCode);

        return $exitCode;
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

    protected function getCwd(): string
    {
        return defined('OMEKA_S_CLI_CWD') ? OMEKA_S_CLI_CWD : getcwd();
    }
}
