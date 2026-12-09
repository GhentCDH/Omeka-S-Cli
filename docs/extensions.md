# Extension commands

An Omeka S module can add its own commands to omeka-s-cli: *extension commands*. While the module is
active, its commands appear in the command list and run like omeka-s-cli's own, with `--help`, the
global options and the data formats. omeka-s-cli itself needs no change for them, and a module that is
disabled or uninstalled adds nothing.

This page is for module authors. Extension commands need omeka-s-cli 0.22.0 or later; older versions
ignore them.

## Write a command

A command is a class that implements `OSC\Extension\Command` from the package
[omeka-s-contrib/omeka-s-cli-extension](https://github.com/omeka-s-contrib/omeka-s-cli-extension):
interfaces only, no code to bundle. Require it for development only, for autocompletion and static
analysis; omeka-s-cli brings its own copy at run time:

```bash
composer require --dev omeka-s-contrib/omeka-s-cli-extension
```

`configure()` declares the name, arguments, options and data formats; `execute()` does the work and
returns the exit code. omeka-s-cli creates the class without constructor arguments.

```php title="src/Cli/HelloCommand.php"
--8<-- "docs/examples/files/extensions/Greeting/src/Cli/HelloCommand.php"
```

The `Context` gives the command its messages (`reporter()`), its data output (`output()`) and the
running Omeka S (`omeka()`: Omeka's service manager, with your module's services, and its API). The
[package README](https://github.com/omeka-s-contrib/omeka-s-cli-extension#readme) describes every
interface.

## Register it

List the command classes under `omeka_s_cli` in the module's `config/module.config.php`:

```php title="config/module.config.php"
--8<-- "docs/examples/files/extensions/Greeting/config/module.config.php"
```

omeka-s-cli reads this from the active modules only. The optional `api` is a Composer version
constraint on the extension package: when the omeka-s-cli in use provides a version outside it, the
module's commands are left out with a warning. As in Composer, `^0.2` allows 0.2.x but not 0.3. The web
interface never loads the command classes.

## Run it

Once the module is installed and active, the command runs like any other:

```bash
--8<-- "docs/examples/extensions.sh:run"
```

```text
Greeting Ada
+-------------+
| Greeting    |
+-------------+
| Hello, Ada! |
+-------------+
```

Messages (`Greeting Ada`) go to stderr and data to stdout, so the data stays clean for a script:

```bash
--8<-- "docs/examples/extensions.sh:json"
```

```text
[
    {
        "greeting": "Hello, Ada!"
    }
]
```

- Return 0 for success, or another exit code to fail. An exception thrown from `execute()` is printed as
  an error and exits 255.
- Messages follow the verbosity: `-q` leaves only errors, `-vv` adds `debug()`.
  `$context->reporter()->isVerbose(Verbosity::Debug)` tells whether to collect detail at all.
- `$context->isOffline()` is true with `--offline` or `OMEKA_S_CLI_OFFLINE=1`; a command that calls a
  remote service of its own should honour it.

## Choose a name and flags

- A name is `prefix:name`: two words of lowercase letters and digits, hyphens allowed inside a word
  (`code-snippet:list`), like omeka-s-cli's own commands.
- The prefix must not be one of omeka-s-cli's own (`module:`, `core:`, `item:`, …).
- The first module that declares a name keeps it; a later one is left out with a warning. Never an
  override.
- An option may not use a flag omeka-s-cli already uses: the global options, `-h`, `-V` and the format
  flags. The [package README](https://github.com/omeka-s-contrib/omeka-s-cli-extension#declare-it-definition)
  lists them.

## Follow the conventions

Commands feel like omeka-s-cli's own when they follow its habits. This one looks a user up by ID or
email:

```php title="src/Cli/UserCommand.php"
--8<-- "docs/examples/files/extensions/Greeting/src/Cli/UserCommand.php"
```

- **Look a resource up through the API** (`omeka()->getApi()->read()`), by ID or by a unique field such
  as the email. An argument's filter can turn what was typed into the lookup.
- **Say what was not found** in your own words ("User 'x' was not found."), rather than passing on
  Omeka's `… entity with criteria … not found`.
- **`--ignore-not-found`**: when given, a missing resource is a warning ending in "Nothing to do.", and
  the command exits 0, as omeka-s-cli's own commands do.
- **Exit codes**: 0 for success, also with warnings; 1 when a check finds problems (an integrity check,
  a validation); an exception exits 255 with its message as an error.

```bash
--8<-- "docs/examples/extensions.sh:user"
```

```text
+---------------+
| Greeting      |
+---------------+
| Hello, Admin! |
+---------------+
User 'nobody@example.org' was not found. Nothing to do.
```

## When a command is missing

A command omeka-s-cli can't use is left out with a warning on stderr, and everything else keeps
working:

```text
Module Greeting: Greeting\Cli\Missing is left out: the class does not exist
```

When you type the name of a command that was left out, "Command … not found" says why, for example
that its module needs another version of the extension API. That is so for a name an extension command
can have (`prefix:name`, with a prefix omeka-s-cli doesn't use); a command declared with another name is
only reported in the warnings. When Omeka S can't be started (not installed, database unreachable), it
says that extension commands could not be loaded; built-in commands keep working.

omeka-s-cli starts Omeka S to find extension commands only for a name in `prefix:name` form that isn't
one of its own, and for the command list. A class with a PHP error that stops PHP itself can break both; turn extension commands
off to get the built-in commands back while you fix it, with `--skip-extensions` or
`OMEKA_S_CLI_SKIP_EXTENSIONS=1`:

```bash
--8<-- "docs/examples/extensions.sh:skip"
```
