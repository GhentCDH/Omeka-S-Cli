# Extension commands (issue #224): design

## Context

erseco (issue #224, replacing closed PR #149 for CodeSnippets) asks that active Omeka S modules can
ship their own omeka-s-cli commands, WP-CLI style, so omeka-s-cli stays module-agnostic. His proposal
(modules extend `OSC\Commands\AbstractCommand`) would turn our internal base class, and through it
adhocore/cli, into a public API. The goal is a simple, elegant public API that hides adhocore; the work
is also the occasion to clean up the command base, building on a reporter refactor that was already
planned.

Outcome: a module declares command classes in its config; when the module is active the commands
appear in `omeka-s-cli`, with help, global options and our message/data output, without changes to
omeka-s-cli and without per-module PHP-Scoper exclusions. Module authors develop against a small,
stable, interfaces-only package that gives them autocompletion and static analysis.

Status: proposal. Everything here, including the naming, is open for discussion with erseco and others.

## Naming
"Extension commands": commands an Omeka S module adds to omeka-s-cli. Used for the docs page, the
opt-out, the namespace `OSC\Extension`, the package `omeka-s-contrib/omeka-s-cli-extension` and internal classes
(e.g. `ExtensionCommandAdapter`, `ExtensionDiscovery`). Not "module commands" (clashes with our `module:*`
commands and the Modules docs page), not "custom commands" (vague). The config key stays
`omeka_s_cli.commands` (unambiguous inside a module's config). Open for discussion.

## Goals
- Active modules register commands declaratively; inactive/uninstalled modules expose none.
- Public API = a separately published package of interfaces (plus one enum), owned by us, no adhocore
  class or type in it; swapping adhocore later touches only omeka-s-cli's internal adapter.
- Built-in commands keep working without a (working) Omeka S instance.
- Messages and data separated: messages on stderr, data on stdout, for every command.

## Non-goals
- Moving the 89 built-in commands onto the public `Command` interface (see "Impact on built-ins").
- Prompts/interactive input, raw `io()`, adhocore `on()` option hooks for extension commands.
- Exposing `ModuleApi`/`ThemeApi`/`SiteApi` or the add-on repositories to extension commands.
- A new `OMEKA_S_CLI` constant: `bin/omeka-s-cli` already defines `OMEKA_S_CLI_VERSION` (and
  `OMEKA_S_CLI_CWD`) before bootstrapping, so a module can test `defined('OMEKA_S_CLI_VERSION')`;
  document that instead.
- A "run another command by name" helper.
- A manifest/cache of extension command names (WP-CLI has none either; see Discovery).

## Anti-goals
- Module code that works from source but breaks in the PHAR because it names an adhocore class.
- One broken module making unrelated built-in commands fail.
- An extension command overriding a built-in (or an earlier module's) command.
- Logic in the contracts package: it must stay interfaces (and the enum) so it rarely needs a release.

## Design

Four steps, each useful and mergeable on its own, in this order.

### Step 1: Reporter, messages to stderr
Status: done (PR #225). The message methods are renamed later, see "Between steps: messages" below.

Extract the verbosity-aware message helpers (`note`, `info`, `warn`, `ok`, `error`, `section`, …) from
`AbstractCommand` into a small `Reporter` class that commands and orchestrators such as `BlueprintApplier`
use (a pure refactor, designed separately), plus one deliberate, user-visible change
(no v1 yet, so allowed): the `Reporter` writes every message (`note/info/warn/ok/error/section/heading/
debug`) to **stderr**. Data (`echo()`, `outputFormatted()`, raw writes) stays on stdout.
- Audit commands that print data through a message helper; move that data to `echo()`/`outputFormatted()`.
- Decided (after feedback in #224): `--json`/`--table`/`--csv`/`--env` no longer imply quiet. They called
  `beQuiet()` only to keep stdout clean, which stderr now does; only `-q` silences messages, so warnings
  stay visible in scripts and CI. Rewrite the AGENTS.md output rule ("`--quiet`/`--json` silence info and
  warnings") and check tests and docs scripts that capture stderr together with stdout (`2>&1`) under a
  format option.
- Remove the `warnExport()` workaround in `src/Commands/Resource/ExportCommand.php`.
- Update tests that assert messages on stdout (`tests/integration.sh` `assert_output_*`,
  `docs/examples/*.sh`), and the docs where they describe output.

### Step 2: OmekaContext, slimmed OmekaInstance
Status: done (PR #226).

The bootstrap is the line between the two classes.

**`OSC\Omeka\OmekaContext`**: where Omeka S is and what can be done without starting it. Built from the
`--base-path` value (or null) and the working directory (`OMEKA_S_CLI_CWD`); never bootstraps by itself.
- Takes over from `AbstractCommand`: `findOmekaPath`, `searchOmekaDir`, `isOmekaDir`, `getOmekaPath`,
  `hasOmekaInstance`, `getOmekaVersion` (from files, `OSC\Helper\OmekaVersion`), `getOmekaInstance`.
  Replaces their method `static` caches with instance state.
- Hands out the `OmekaInstance`: bootstraps once per process (via `OmekaInstanceFactory`), and for the
  installed variant checks installed and elevates privileges. Two methods rather than a bool flag
  (AGENTS.md naming rule), one for "installed and elevated" (today's `getOmekaInstance()`), one for
  "bootstrapped only" (today's `getOmekaInstance(false)`, ~10 callers: core:status/version/install/update,
  the list commands, blueprint export/applier). Names left to the builder.
- Usable by the entry point (discovery, before any command is parsed) and by commands that must not
  bootstrap (`core:download`, `core:update`, `config:create-db-ini`).
- `AbstractCommand` keeps thin pass-throughs (as with the Reporter) so command call sites barely change.

**`OSC\Omeka\OmekaInstance`**: a running Omeka S in this process; exists only after bootstrap. Keeps
`getPath()`, `getServiceManager()`, `getApi()`, `getStatus()`, `getApplication()`.
- Loses `getModuleApi()`, `getThemeApi()`, `getSiteApi()` and their construction in `init()`.
- `init()` (bootstrap) moves to `OmekaInstanceFactory`/`OmekaContext`; `elevatePrivileges()` moves to
  `OmekaContext`. Drop the redundant `->elevatePrivileges()` calls in commands that already got an
  elevated instance (`src/Commands/User/*`, `Vocabulary/DeleteCommand`, …); `BlueprintExporter`
  (`exportSites()`) must get its elevation from the context instead.

**API classes depend on the instance** (decided): `ModuleApi`, `ThemeApi`, `SiteApi` take an
`OmekaInstance` in the constructor (they need a bootstrapped Omeka; holding an instance says so) and ask it
for the service manager. Domain base commands get protected `moduleApi()`/`themeApi()`/`siteApi()`
(`AbstractModuleCommand`, `AbstractThemeCommand`, `AbstractSiteCommand`; other callers construct directly).
`SettingsImport` and `OmekaCatalog` (today `new …Api($serviceManager)`) adapt. Remove the unused static
`ModuleApi::getInstance()`. A reload (`ModuleApi::reload()`, `ThemeApi::reloadThemeManager()`) is local to
its object; current callers reload and read through the same object, so per-use objects are safe.

### Between steps: messages (lines, names, colours)
A separate PR (decided 2026-12-06), independent of step 3: the two land in either order. It brings the
internal `Reporter` in line with the public one, and follows common practice (SymfonyStyle, Laravel,
PSR-3, no-color.org) instead of inventing:
- Every message method prints one line; the `$eol` parameters go. A "Download … ... done" step line is
  one call that wraps the work: `info('Download …', work: fn () => …, done: 'done')`, after Laravel's
  `task()`. It prints `failed` when the work throws, then passes the exception on.
- `ok()`/`warn()` become `success()`/`warning()`. `note`, `info`, `debug` and `error` keep their names:
  each method is a verbosity tier, and the names (logging/Symfony vocabulary) say when a message shows.
- `error()` messages print under `-q` (as in Symfony since 2.8); the public `Reporter` relies on it.
- Colour only marks status: success green, warning yellow, error red, debug dim, section title cyan;
  note and info plain. No `Warning:`/`Error:` labels. No colour when the output is not a terminal or
  `NO_COLOR` is set; a global `--color <auto|always|never>` overrides both.

### Step 3: the contracts package, the output enum, the internal adapter

#### 3a. Contracts package (decided: interfaces only)
A separate Composer package, published on Packagist from its own small repository (Packagist needs a
`composer.json` at a repository root; a folder in this repo would need a subtree-split action). Package
`omeka-s-contrib/omeka-s-cli-extension` in the omeka-s-contrib organisation (decided 2026-12-05: a
community home for an API that module authors depend on), namespace `OSC\Extension` (under `OSC\`, so
the existing `scoper.inc.php` exclusion already covers it). First release 0.1.0 (1.0.0 once a real module,
CodeSnippets, has been ported); omeka-s-cli requires it through a composer `vcs` repository until it is
on Packagist. Contents: interfaces and one enum, no logic. Its semver is
the module-command API version. omeka-s-cli `require`s it; module authors `require-dev` it.

```php
namespace OSC\Extension;

/**
 * A command provided by an Omeka S module.
 *
 * Register it in the module's config/module.config.php:
 *     'omeka_s_cli' => ['commands' => [\MyModule\Cli\ListCommand::class]]
 * While the module is active, omeka-s-cli lists and runs it like its own commands. The class is
 * instantiated without constructor arguments.
 *
 * Lifecycle: omeka-s-cli calls configure() to learn the name, arguments and options, parses the command
 * line (adding the global options --base-path, -q, -v, --offline, --color), then calls execute().
 */
interface Command
{
    /** Declare the command's name, description, arguments, options and output formats. */
    public function configure(Definition $definition): void;

    /**
     * Run the command.
     *
     * @return int The exit code: 0 for success. An exception thrown from here is printed as an error
     *             and exits non-zero.
     */
    public function execute(Input $input, Context $context): int;
}

/** What configure() declares. Every method returns the definition, so calls can be chained. */
interface Definition
{
    /**
     * The command name as typed, always 'prefix:name', e.g. 'code-snippet:list'. The prefix must not be
     * one that omeka-s-cli's own commands use (module:, core:, item:, …).
     */
    public function name(string $name): static;

    /** One line, shown in the command list and in --help. */
    public function description(string $description): static;

    /**
     * A positional argument.
     *
     * @param string $raw     '<file>' required, '[file]' optional, '[files...]' optional and repeatable
     *                        (only the last argument may repeat).
     * @param mixed  $default Value when an optional argument is left out.
     */
    public function argument(string $raw, string $description = '', mixed $default = null): static;

    /**
     * An option.
     *
     * @param string        $raw     '-f --force' a switch (false when not given); '--level <n>' requires
     *                               a value; '--level [n]' takes an optional value. The short form is
     *                               optional. Must not reuse a flag omeka-s-cli already uses: the global
     *                               options (-h --help, -V --version, -v --verbose, --verbosity,
     *                               -b --base-path, -q --quiet, --offline, --color, --debug) and the format
     *                               flags the command offers (-j, -t, -c).
     * @param callable|null $filter  Converts the given value, e.g. 'intval'.
     * @param mixed         $default Value when the option is not given.
     */
    public function option(string $raw, string $description = '', ?callable $filter = null, mixed $default = null): static;

    /** One example invocation, shown in --help; call it again for more. */
    public function usage(string $text): static;

    /** The data formats the command offers; each adds its flag (-j, -t, -c). */
    public function outputFormats(OutputFormat ...$formats): static;
}

/** The parsed command line. Only the command's own arguments and options; never the global ones. */
interface Input
{
    /**
     * One argument or option by its camelCase name ('--active-only' → 'activeOnly', '[file]' → 'file').
     *
     * @throws \InvalidArgumentException For a name the command did not declare (catches typos).
     */
    public function value(string $name): mixed;

    /** All of the command's arguments and options, keyed by camelCase name. */
    public function values(): array;
}

/** What execute() can use besides its input. */
interface Context
{
    /** Messages for the user. */
    public function reporter(): Reporter;

    /** Data: the command's result. */
    public function output(): Output;

    /** The running Omeka S: installed, bootstrapped, with administrator rights. */
    public function omeka(): Omeka;
}

/**
 * Messages for the user. They go to stderr, so they never mix with data on stdout, and follow the
 * verbosity: -q leaves only errors; -v adds debug(). Each call prints one line. Colour only marks
 * status, and is off when the output is not a terminal, with NO_COLOR, or with --color never.
 */
interface Reporter
{
    /** A step or remark, e.g. 'Exporting 12 snippets'. */
    public function note(string $message): void;

    /** Detail: why or where (selected versions, paths, URLs). */
    public function info(string $message): void;

    /** An outcome, e.g. 'Snippet 3 deleted.'. Shown in green. */
    public function success(string $message): void;

    /** Something the user should know about that did not stop the command. Shown in yellow. */
    public function warning(string $message): void;

    /**
     * An error message, shown in red, also with -q. To fail the command, return a non-zero exit code
     * or throw.
     */
    public function error(string $message): void;

    /** Only shown with -v. Shown dimmed. */
    public function debug(string $message): void;

    /** A heading for a group of messages, with an optional detail and status, e.g. 'Modules', 'CodeSnippets', 'installed'. */
    public function section(string $title, ?string $detail = null, ?string $status = null): void;
}

/** Data output on stdout. Never silenced by -q. */
interface Output
{
    /** The format the user chose with -j/-t/-c, or $default when none was given. */
    public function format(OutputFormat $default): OutputFormat;

    /**
     * Print data in the chosen format (see format()). Table and CSV take a list of rows (arrays of
     * columns); other data is printed as JSON.
     */
    public function formatted(mixed $data, OutputFormat $default = OutputFormat::Json): void;

    /** Print text exactly as given, e.g. an exported document. */
    public function raw(string $text): void;
}

/** The running Omeka S instance. */
interface Omeka
{
    /** The Omeka S root directory. */
    public function getPath(): string;

    /** Omeka's service manager: Omeka's services and your module's own. */
    public function getServiceManager(): \Laminas\ServiceManager\ServiceManager;

    /** Omeka's API manager (search, read, create, update, delete resources). */
    public function getApi(): \Omeka\Api\Manager;
}

/** The data formats a command can offer, with their flags. */
enum OutputFormat: string
{
    case Json = 'json';    // -j / --json
    case Table = 'table';  // -t / --table
    case Csv = 'csv';      // -c / --csv
}
```

Example extension command:

```php
namespace CodeSnippets\Cli;

use OSC\Extension\{Command, Context, Definition, Input, OutputFormat};

final class ListCommand implements Command
{
    public function configure(Definition $definition): void
    {
        $definition
            ->name('code-snippet:list')
            ->description('List the code snippets')
            ->option('--active-only', 'Only list active snippets')
            ->outputFormats(OutputFormat::Table, OutputFormat::Json);
    }

    public function execute(Input $input, Context $context): int
    {
        $snippets = $context->omeka()->getServiceManager()
            ->get('CodeSnippets\Manager')   // illustrative service name
            ->all($input->value('activeOnly'));
        if (!$snippets) {
            $context->reporter()->warning('No snippets found.');   // stderr
        }
        // always output the result, so `-j` gives [] rather than nothing
        $context->output()->formatted($snippets, OutputFormat::Table);
        return 0;
    }
}
```

Contract notes:
- Laminas and Omeka types in signatures are safe: both stay unprefixed in the PHAR. Never PSR or other
  vendor types (they are prefixed in the PHAR). The package `suggest`s, not requires, Laminas/Omeka.
- No exception classes in the contract: `WarningException` stays internal; a module warns with
  `reporter()->warning()` and returns 0.
- The definition syntax (`<a>`, `[a]`, `[a...]`, `-f --force`, `--level <n>`, `--level [n]`) is documented
  as ours; today adhocore parses it.

#### 3b. omeka-s-cli implements the contracts
- `composer require` the package; the classes are unprefixed (`OSC\` exclusion); verify in the PHAR.
- `OSC\Omeka\OmekaInstance implements OSC\Extension\Omeka`.
- The internal `Reporter` (step 1) backs `OSC\Extension\Reporter` through a thin wrapper: after the
  messages PR its `info()`/`debug()` return the result of their `work:` closure (`mixed`), and PHP does not
  let an implementation widen the contract's `void`. The contract stays one line per call without
  `work:`; that can be added in a minor release if module authors ask for it.
- The output logic of `AbstractCommand::outputFormatted()` moves into an internal `Output` implementation
  (like the Reporter), used by both `AbstractCommand` and extension commands.
- **Built-ins move to `OutputFormat` too** (decided): `AbstractCommand` gets
  `outputFormats(OutputFormat …)`, `outputFormat(OutputFormat $default)` and
  `outputFormatted(…, OutputFormat)`; `optionJson()`/`optionTable()`/`optionCSV()`/`optionEnv()` and
  `getOutputFormat()` go (~50 declarations, ~24 call sites, direct `values()['json']` reads included).
  CLI flags unchanged (`-j`, `-t`, `-c`, `-e`). `env` stays internal for `config:modules`/`config:themes`
  (not in the public enum; command-local option or internal case, builder's choice). The debug formats
  `print_r`/`var_export` and `raw` leave `outputFormatted()` (raw → the raw output method).

#### 3c. The adapter (internal)
**`ExtensionCommandAdapter extends AbstractCommand`**, built from an extension command instance; the only place an
extension command meets adhocore.
- Calls the module's `configure()` with an internal `Definition` implementation, then replays it on
  adhocore (so parsing and `--help` work); inherits the global options (`--base-path`, `-q`, `-v`,
  `--verbosity`, `--offline`).
- Its `execute()` builds the `Input` (its own values minus the global options), the `Context` (reporter,
  output, and the installed, elevated `OmekaInstance` from the `OmekaContext`), calls the module's
  `execute()` and returns its exit code.

#### Impact on built-ins
- Changed anyway (3b): `OmekaInstance`, `Reporter` and the new `Output` implement the contracts;
  `OutputFormat` replaces the format helpers; `AbstractCommand` delegates its output to `Output`.
- Not migrated onto `OSC\Extension\Command` (non-goal). Built-ins need far more than the contract:
  `OmekaContext` before bootstrap (`core:download`, `core:update`), a not-installed instance
  (`core:status`, `core:install`), running other commands (`runInNewProcess()`, `app()` in
  `BlueprintApplier`), `primeValue()`, `skipMissing()`, dry-run helpers, the `env` format, the add-on
  repositories, adhocore `on()` hooks. Migrating would either leak these into the contract or need an
  internal extended context, for 89 commands, with no user-visible gain. The adapter keeps that door open:
  a built-in can be ported later, one at a time, if an internal context is ever added.

### Step 4: discovery
Declared in a module's `config/module.config.php` (decided on the key):
```php
'omeka_s_cli' => ['commands' => [\CodeSnippets\Cli\ListCommand::class, /* … */]],
```
Read per module, not from the merged `Config` (changed after feedback in #224): Laminas
`ArrayUtils::merge` appends lists and overwrites string-keyed scalars, so in the merged config a second
module's `'api'` overwrites the first, and the `commands` list no longer says which module a class came
from. Instead, discovery walks Laminas' `ModuleManager::getLoadedModules()` (Omeka passes only the active
modules to `setModules()` in `Omeka\Mvc\Application`, so inactive modules are never there) and reads each
module's own `getConfig()['omeka_s_cli']`: every command keeps its module (for warnings) and its module's
`api` constraint. The config shape stays as above. Command classes autoload through Omeka's module
autoloader (`AbstractModule::getAutoloaderConfig()`).

When (follows WP-CLI, which also loads WordPress for help and unknown commands and has no name manifest):
- `argv[1]` is a built-in command: no discovery, behaviour unchanged.
- `argv[1]` is not a built-in: find the instance through `OmekaContext` (pre-read `-b`/`--base-path` from
  argv, since adhocore picks the command before parsing options), bootstrap, register extension commands,
  then dispatch; still unknown → the usual "command not found".
- Plain `omeka-s-cli` / `--help` (command list) inside an instance (decided): best effort,
  bootstrap and list extension commands too; if Omeka S can't start (not installed, DB unreachable) show the
  built-in list silently. Outside an instance: unchanged. Check that an unreachable database does not hang
  the list on a long connect timeout.

Bootstrap only for discovery when needed (summary):

| Typed | Bootstrap to discover? |
|---|---|
| a built-in command (with or without `--help`) | no; the command bootstraps itself only if it needs Omeka, as today |
| a name that is not built in (extension command or typo) | yes; found → runs on that same instance (one bootstrap per process); not found → "command not found" |
| plain `omeka-s-cli` / `--help` inside an instance | yes, best effort; fallback: built-in list |
| the same outside an instance | no |

Opt-out (decided: both forms): `--skip-extensions`, with `OMEKA_S_CLI_SKIP_EXTENSIONS=1` as its
default (same pattern as `--offline` / `OMEKA_S_CLI_OFFLINE`); pre-read from argv like `--base-path`. When
set, rows 2 and 3 never bootstrap. For troubleshooting a module whose command class has a PHP fatal error
(which can't be caught and would otherwise break the command list and every non-built-in name).

Names (decided, tightened after feedback in #224): an extension command name must be `prefix:name`, and
the prefix may not be one that a built-in command uses (`module:`, `core:`, `item:`, …, derived from the
registered built-ins, not a hard-coded list). Unprefixed names (like the built-in `self-update`) stay
reserved for omeka-s-cli. Documented for authors; a future built-in under a new prefix can still clash,
which is rare.

Broken declarations (decided: warn and skip): class missing, does not implement
`OSC\Extension\Command`, constructor or `configure()` throws, name without prefix, reserved prefix, name
already taken (by an earlier module), or the module's `api` constraint not met → a warning naming module
and class, that command (or, for `api`, that module's commands) left out, everything else works. Never
override.
- *Proposed:* discovery does not print; it returns its warnings and the `Application` prints them after the
  command is parsed, at that command's verbosity (like `reportRepositoryWarnings()`), so `--quiet`
  silences them.
- Decided (after feedback in #224): say why a command was skipped. Discovery records a reason per skipped
  command. When the typed name matches a skipped command, "command not found" adds that reason (e.g.
  "code-snippet:list is provided by module CodeSnippets, which needs extension API ^1.2; this omeka-s-cli
  provides 1.1"). For a module skipped as a whole (`api` mismatch), discovery still tries, guarded, to
  instantiate its classes and call `configure()` to learn their names; if that fails, "command not found"
  adds a general line naming the skipped module and why. Otherwise a module that needs a newer
  omeka-s-cli looks like a typo.

Unknown name while Omeka S can't start (not inside an instance, not installed, DB unreachable).
*Proposed:* report the usual "command not found", plus one line saying extension commands could not be loaded
and why (so `modul:list` with the DB down is a plain typo error, not a bootstrap failure, and a real module
command isn't silently "not found").

Class loading. *Proposed:* load the contracts (`OSC\Extension\*`) before bootstrapping, so a module that
wrongly bundles the package in its own `vendor/` (Composer prepends its autoloader) can't swap in another
version. Author docs: the package is a `require-dev` dependency only.

Hooks: `bin/omeka-s-cli` + `OSC\Cli\Application` (`handle()`, `commandFor()`/`notFound()`/`showHelp()`
paths in adhocore's `Application`).

### PHAR
`OSC` (including `OSC\Extension`), `Omeka`, `Laminas` stay unprefixed (`scoper.inc.php`), so module
classes implement the contracts and receive `OmekaInstance`/Laminas objects safely. No per-module scoper
exclusions. Must be verified with a `--phar` run.

## Testing / verification
- Unit: `Reporter` (tiers, stderr), `Output` (formats, raw), `OmekaContext` (path detection with temp dirs,
  base-path errors, version), the `Definition` implementation and its replay on adhocore, `Input` (own
  values only, unknown name throws), discovery rules (built-in short-circuit, missing or reserved prefix,
  duplicate or invalid class, `api` mismatch → warning + skipped, reason shown on "command not found",
  two modules with different `api` constraints, help-list fallback) with fake loaded modules.
- Integration: a test module under `tests/fixtures/` (e.g. `CliTestModule` with commands using
  `reporter()`, `omeka()`, `output()->formatted()`/`raw()`, a non-zero exit code, and one broken
  declaration), installed and activated in the dev container; run through a fresh PHAR (`box compile`,
  `tests/integration.sh --phar`): listed in `omeka-s-cli`, `--help` works, runs, `--json` on stdout and
  messages on stderr, exit code passed through, inactive module → not found, broken declaration → warning
  and skip, built-ins outside an instance unaffected, `--skip-extensions` / `OMEKA_S_CLI_SKIP_EXTENSIONS`
  hide the extension commands without bootstrapping.
- Docs: a page for module authors (`docs/` extension guide) with a tested example in `docs/examples/`
  (+ `SCRIPTS` entry in `tests/docs-examples.sh`), covering registration, the name/prefix rule, the
  stdout/stderr rule, exit codes and the `require-dev` advice.
- Full regression after each step: `vendor/bin/phpunit`, `tests/integration.sh --phar`,
  `tests/docs-examples.sh` (in the container, `-u 1000:1000`).

## Left to the builder
Method names on `OmekaContext`, the internal class names (adapter, `Definition`/`Input`/`Context`/`Output`
implementations) and their location, how the Reporter gets its stderr stream and one-line calls, the
test module's name, doc page structure.

## API version check (decided)
Optional per module: `'omeka_s_cli' => ['api' => '^1.1', 'commands' => [...]]`, a Composer constraint on
the contracts package version, read from the module's own config (see Step 4: it would not survive the
merged config). Discovery compares it with the bundled package version (e.g. via
`Composer\InstalledVersions`, or a version constant if that proves unreliable in the PHAR; builder's
choice) and, on a mismatch, warns and skips that module's commands, giving the reason when one of them is
typed. No `api` key → no check. Names
confirmed: package `omeka-s-contrib/omeka-s-cli-extension`, namespace `OSC\Extension`.

## Coverage of erseco's request (#224)
| His item | This design |
|---|---|
| Active modules declare and register commands | yes, `omeka_s_cli.commands` |
| No omeka-s-cli change per module | yes |
| Inactive/uninstalled modules expose nothing | yes (only active modules are loaded) |
| In the command list, `--help` per command | yes (list: best-effort bootstrap) |
| Access to Omeka services, reuse CLI infrastructure | services: `omeka()->getServiceManager()`; parsing, global options, formats, error handling via the adapter. Different from his proposal: an interfaces-only contracts package instead of extending `AbstractCommand` |
| Duplicates detected, never override | yes; names must be `prefix:name` with a prefix no built-in uses |
| Commands from the `--base-path` instance | yes (pre-read before dispatch) |
| Built-ins work without Omeka S | yes (no discovery for built-in names) |
| Source and PHAR, no per-module scoper exclusions | yes (`OSC\Extension` unprefixed) |
| Discovery can be disabled | yes, `--skip-extensions` / `OMEKA_S_CLI_SKIP_EXTENSIONS` |
| Modules work in the web UI without the CLI | yes (config holds class-name strings; command classes never load there) |
| `OMEKA_S_CLI` constant | existing `OMEKA_S_CLI_VERSION` documented instead |

## Next steps
1. Feedback on this design in issue #224 (first round incorporated: per-module config reading, no implied
   quiet, skip reasons, required prefix, example output).
2. Implementation plans, one per step (steps 1 and 2 done). The contracts repository
   `omeka-s-contrib/omeka-s-cli-extension` exists (created 2026-12-06); step 3 fills it.
3. Once the contracts package exists, erseco ports CodeSnippets onto it as the first real module and
   reports back.
