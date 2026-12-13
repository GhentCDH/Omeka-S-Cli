# Database

`db:export` and `db:import` back up and restore the database of an Omeka S instance, or copy it to
another one. They run the MariaDB (or MySQL) client tools with the credentials in `config/database.ini`.
`db:clear` empties the database. The commands never start Omeka S, so they also work on an instance that
is broken.

## Back up the database

`db:export` writes the whole database to a file. A name ending in `.gz` gives a compressed dump:

```bash
--8<-- "docs/examples/database.sh:export"
```

```text
Export database omeka ... done
Database 'omeka' exported to '/home/backup/backups/omeka-2026-12-09.sql.gz' (14.7 MB).
```

The file is readable by you only: it holds password hashes and API keys. It is written as
`<name>.part-<random>` and only gets its name once the dump is complete, so a failed export never
leaves a file that looks like a backup. An existing file is not replaced unless you add `--force`, and a file inside
the Omeka S folder is refused (the web server may serve it).

The rows of the `session` table are left out: they are logins that are over once a backup is
restored. To leave out the rows of more tables, name them with `--exclude-data`; the tables
themselves are still created, empty:

```bash
--8<-- "docs/examples/database.sh:exclude-data"
```

With the Log module, leave out `log` too (`--exclude-data job,log`): its rows refer to jobs.

The dump never names the database, so it loads into a database of any name. Give `-` instead of a
file to write the dump to standard output, and `--gzip` to compress it there.

The database is half of a backup: uploaded media live in the `files/` folder. Back that up too, for
example:

```text
tar -czf ~/backups/omeka-files-2026-12-09.tar.gz -C /var/www/omeka-s files
```

## Restore a backup on the same instance

`db:import` replaces everything in the database with the dump: every table, view, routine and event
is dropped first, so tables of modules installed after the backup do not survive. On a terminal it
asks first:

```text
This replaces all contents of database 'omeka' (/var/www/omeka-s) with '/home/backup/backups/omeka-2026-12-09.sql.gz'. Continue? [y/N]
```

In a script, where it can't ask, confirm with `--force`:

```bash
--8<-- "docs/examples/database.sh:restore"
```

```text
Check /home/backup/backups/omeka-2026-12-09.sql.gz ... done
Emptied database 'omeka': 31 table(s), 0 view(s), 0 routine(s), 0 event(s) dropped.
Load /home/backup/backups/omeka-2026-12-09.sql.gz ... done
Database 'omeka' imported from '/home/backup/backups/omeka-2026-12-09.sql.gz'.
```

Before anything is dropped, the whole dump is read and checked: a compressed dump must be complete,
and it must create at least one table. There is no undo: export the database first if you may want it
back.

## Copy an instance to another server

Export on one server and import on the other. The databases may have different names: the dump
loads into the database in the target's `config/database.ini`.

```bash
--8<-- "docs/examples/database.sh:copy"
```

Copy the `files/` folder as well. After the import, `db:import` compares the database with the code of
the target and warns about what does not match:

```text
The database is from Omeka S 4.1.1, the code is 4.2.1: run core:migrate.
Module Mapping is 2.0.0 in the database and 2.1.0 in modules/: run module:upgrade Mapping if the code is newer.
Module NoSuchModule 1.0.0 is in the database but not in modules/.
Theme freedom is used by a site but not in themes/.
```

Both commands can also stream the dump: `db:export -` writes it to standard output, `db:import -` reads
it from standard input. The import needs `--force`, since there is no terminal to confirm on:

```bash
--8<-- "docs/examples/database.sh:copy-pipe"
```

Over SSH, put `ssh old-server 'cd /var/www/omeka-s && omeka-s-cli db:export --gzip -'` on the left of
the pipe. The import copies the dump to a private temporary file and checks it in full before the
database is emptied. Use `--gzip` in a pipe: the import can't see whether the export succeeded, but a
compressed dump only gets its end when the export completes, so a failed export is refused instead of
loaded in part. Plain SQL cut short can't be told from a complete dump.

## Empty the database

`db:clear` drops every table, view, routine and event in the database; the database itself stays. Omeka S
is then no longer installed: install it again with `core:install`, or with a `blueprint:deploy` that runs
the core phase. On a terminal it asks first; in a script, confirm with `--force`:

```bash
--8<-- "docs/examples/database.sh:clear"
```

```text
Emptied database 'omeka': 31 table(s), 0 view(s), 0 routine(s), 0 event(s) dropped.
Database 'omeka' cleared.
```

There is no undo: export the database first if you may want it back.

## Requirements and limits

- **MySQL or MariaDB only.** A `config/database.ini` that names another driver (for example
  `pdo_sqlite` on a patched Omeka S) is refused.
- **Client tools.** `db:export` and `db:import` run `mariadb-dump` and `mariadb`, or `mysqldump` and `mysql` when
  MariaDB's are not installed. MariaDB's tools also work with a MySQL server, and only they can leave
  out table rows: without them, `--exclude-data` is refused and the `session` rows are included.
  Install them with `apt install mariadb-client` (Debian, Ubuntu) or `dnf install mariadb`
  (Fedora, RHEL). `db:clear` needs no client tools.
- **Database rights.** The user in `config/database.ini` needs all rights on its own database
  (`GRANT ALL ON omeka.* TO 'omeka'@'%'`), and should have rights on that database only: an import
  runs the SQL of the dump with them.
- **Dumps of other tools.** A dump of one database made by `mysqldump` or `mariadb-dump` loads, also
  with `--databases` (its statements that create or switch to the database are left out). The
  `DEFINER` of views, triggers and routines becomes the importing user, and GTID and binary log
  statements are left out, so a dump an administrator made loads with the rights above. Refused: a
  dump of several databases (`--all-databases`), and a file that creates no table (rows only). Backups
  that are not SQL (mydumper folders, mariabackup or XtraBackup copies) can't be imported.
- **Collations.** MariaDB 11 creates new databases with a `uca1400` collation that MySQL and older
  MariaDB versions do not know. Omeka S creates its tables with `utf8mb4_unicode_ci`, so its own tables
  load anywhere; a module table that uses the server's default may not.
- **Large rows.** The tools handle rows up to 256 MB. The target server must allow the largest row
  too: if an import stops with "Got a packet bigger than 'max_allowed_packet'", raise
  `max_allowed_packet` in the server's configuration.
- **A plain `.sql` file cut short is not detected**: it loads up to where it stops. A `.gz` dump that
  is cut short is refused, so prefer compressed backups.

## Reference

All commands also accept the [global options](../reference/global-options.md).

--8<-- "build/docs/commands/db-export.md"

--8<-- "build/docs/commands/db-import.md"

--8<-- "build/docs/commands/db-clear.md"
