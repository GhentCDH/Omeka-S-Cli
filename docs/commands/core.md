# Core

The `core:*` commands download, install, update and inspect Omeka S itself. Together with
[`config:create-db-ini`](#configure-the-database-connection) they take a server from an empty directory to
a working Omeka S installation.

## Download Omeka S

`core:download` fetches an Omeka S release from GitHub, verifies it, and unpacks it into the
destination directory. Without a version it downloads the latest release.

```bash
--8<-- "docs/examples/core.sh:download"
```

The destination must be empty, unless you pass `--force`. Add `--create-destination` to create a
directory that does not exist yet. To pin a release, give its version number:

```bash
--8<-- "docs/examples/core.sh:download-version"
```

## Install the core from a release ZIP

Use a release ZIP you already have (a path, a URL or a `gh:`/`gl:` file, see [Refer to files](../usage.md#refer-to-files)) instead of
downloading one:

```bash
--8<-- "docs/examples/core.sh:download-source"
```

## Configure the database connection

Omeka S reads its database credentials from `config/database.ini`. `config:create-db-ini` writes that
file for the installation in the current directory:

```bash
--8<-- "docs/examples/core.sh:database-ini"
```

The database must exist and the user must be allowed to create tables in it. Pass the password from
an environment variable or a secret store, so it does not end up in your shell history.

## Install Omeka S

`core:install` runs the Omeka S installer: it creates the database tables, the administrator account,
and the basic settings.

```bash
--8<-- "docs/examples/core.sh:install"
```

!!! warning "Set the administrator password"
    Without `--admin-email` and `--admin-password`, the administrator is `admin@example.com` with the
    password `admin`. Always set both on a server that others can reach.

## Check the status

`core:status` reports `not_installed`, `needs_migration` or `installed`. `core:version` prints the
version of the code on disk (add `--installed` for the version recorded in the database).

```bash
--8<-- "docs/examples/core.sh:status"
```

```text
installed
4.2.1
```

For scripts, the `--is-installed`, `--needs-migration` and `--is-ready` flags print nothing and
answer through the exit code (0 for yes, 1 for no). When the database can't be reached, they fail with the
connection error and exit code 255; a database host that does not answer at all takes up to 10 seconds. That makes an installation step safe to re-run:

```bash
--8<-- "docs/examples/core.sh:is-installed"
```

`--json` gives the full status as an object:

```bash
--8<-- "docs/examples/core.sh:json"
```

## Update Omeka S

`core:update` replaces the Omeka S code with a newer release (the latest, unless you name a version).
It replaces `application/`, `vendor/` and the files in the root directory, and leaves `config/`,
`files/`, `logs/`, `modules/` and `themes/` alone. A new release can change the
database schema; `core:migrate` applies those changes, like the *Update database* button in the
admin interface.

The new files are first copied to a private staging directory, next to the Omeka S directory when
it can and inside it otherwise. It has a random name that cannot be guessed, only you can read it,
and its `.htaccess` denies web access and directory listings. Keep directory listings off for the
folder that holds it (they usually are), so its name does not show up there. To stage the files
outside every web root, pass `--stage-dir` with a directory on the same filesystem as Omeka S.
Then the files are swapped in one entry at a time. If that fails, the previous
files are put back, so a failed update leaves the old core in place. A file you cannot write to
yourself, such as a `.htaccess` owned by another user, does not stop the update, as long as you can
write to the Omeka S directory. A core folder you cannot write to, such as `application/` owned by
the web server, does: the update then rolls back.

If the staging directory has to stay (it then holds the only copy of the previous files) or cannot
be removed, `core:update` says where it is, also under `--quiet`; the exit code stays 0 when the
update itself worked. A staging directory left by an earlier, interrupted run is reported at the
start of the next `core:update`. Check its `old/` files, then remove it.

A customised `.htaccess` is replaced by the release's; the previous one is saved next to it as
`.htaccess.bak-<date-time>`, so you can merge your changes back. Add `--backup` to keep the replaced
files under `~/.omeka-s-cli/backups/core/<version>/<date-time>/` instead of deleting them.

Add `--migrate` to apply the database changes right after the update:

```bash
--8<-- "docs/examples/core.sh:update"
```

!!! tip "Back up first"
    Take a database dump and a copy of the Omeka S directory before updating a production instance.

## Apply database migrations

After the code is updated without `--migrate`, the database is behind: `core:status` reports
`needs_migration`. Until the migrations have run, every command that works on the installation
(modules, themes, users, sites, items, settings, ...) refuses to start and asks you to run
`core:migrate`. Only the `core:*` commands still work.

```bash
--8<-- "docs/examples/core.sh:migrate"
```

A release without database changes needs no migration; `core:migrate` then only records the new
version, so `core:version --installed` shows it.

## Work outside the Omeka S directory

Every command that operates on an installation finds it by looking at the current directory and its
parents. From anywhere else, point to it with `--base-path`:

```bash
--8<-- "docs/examples/core.sh:base-path"
```

## Reference

All commands also accept the [global options](../reference/global-options.md).

--8<-- "build/docs/commands/core-download.md"

--8<-- "build/docs/commands/config-create-db-ini.md"

--8<-- "build/docs/commands/core-install.md"

--8<-- "build/docs/commands/core-status.md"

--8<-- "build/docs/commands/core-version.md"

--8<-- "build/docs/commands/core-update.md"

--8<-- "build/docs/commands/core-migrate.md"
