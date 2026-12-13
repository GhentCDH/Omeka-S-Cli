# Install automation with blueprints

A blueprint is a JSON file that describes an Omeka S instance: the modules and themes it needs, the
files to place in it, the vocabularies and resource templates to import, the users, the sites and the
settings. `blueprint:deploy` reads it and runs the omeka-s-cli commands that bring an instance to that
state. With the database credentials on the command line, the same command also downloads and
installs Omeka S, so one command takes an empty server to a working site.

The format is the shared [Omeka S blueprint specification](https://omeka-s-contrib.github.io/omeka-s-blueprints/),
which documents every key. omeka-s-cli validates against its release v0.2.0. This page explains how omeka-s-cli applies a blueprint; the commands and
their options are on the [Blueprints commands page](../commands/blueprints.md).

## Write a blueprint

This blueprint, saved as `~/blueprints/site.blueprint.jsonc` like the other examples on this page,
sets up a small collection site:

```jsonc
--8<-- "docs/examples/files/blueprints/site.blueprint.jsonc"
```

Blueprints may contain `//` and `/* */` comments and trailing commas (*jsonc*). The `$schema` key
gives editors that understand JSON Schema completion and inline validation. Every key is optional.

A few things the specification leaves to the tool:

- A module given only by name gets the state `activate` (install and enable). `install` installs it
  without enabling it; `download` only puts the files in `modules/`.
- Without a `source`, a module or theme is looked up by name, as `module:download <name>` and
  `theme:download <name>` do. Its `source` is a release ZIP or a git repository:
    - a git repository is `gh:owner/repo`, `git@host:path.git`, an `http(s)://` URL that ends in `.git`,
      or `https://github.com/owner/repo`, each with an optional `#<branch, tag or commit>`;
    - a ZIP is any other `http(s)://` URL, a local ZIP (relative to the file that declares it), or a ZIP
      in a repository (`gh:owner/repo@v1.0:dist/Module.zip`).

  `version` picks the repository release, or the git ref when the source has no `#ref`; a ZIP pins the
  release itself. The name and the version are their own keys: `CleanUrl:3.4` is not a source.
- A module or theme that is already in `modules/` or `themes/` is used as it is, unless `version`
  differs from the one on disk or you deploy with `--update`.
- A user without `password` cannot log in until a password is set (for example with *Forgot
  password*). `role` defaults to `author`.
- A site is identified by its `slug`; a site without one is matched to an existing site by its title.
  Its `theme` must be listed in `themes`; `default` ships with Omeka S and always counts.
- A new site takes newly created items unless it says `"assignNewItems": false`. A deploy with
  `--update` changes that setting only when the blueprint gives it.
- `settings` is a map of global settings, or a list of maps and `$import` references merged in order
  (a later value wins).
- `items` and `itemSets` are created by the content phases, see [Content](#content). `meta`,
  `preferredVersions.php` and top-level `x-` keys other than `x-omeka-s-cli` are accepted and ignored.

Check the blueprint before you deploy it:

```bash
--8<-- "docs/examples/blueprints.sh:validate"
```

## Deploy from scratch

Point `--base-path` at an empty directory (or one that does not exist yet) and give the credentials of
an existing, empty database:

```bash
--8<-- "docs/examples/automation/blueprint-deploy.sh:deploy"
```

The deploy downloads Omeka S, writes `config/database.ini`, installs Omeka S, and then runs the other
phases. The database must exist and the user must be allowed to create tables in it: the deploy does
not create databases. See [the core phase](#the-core-phase) for the details.

!!! warning "Set the administrator"
    The administrator comes from `--admin-name`, `--admin-email` and `--admin-password`, else from
    `install.admin` in the blueprint. Without either, it is `admin@example.com` with the password
    `admin`. Always pass `--admin-password` from an environment variable or a secret store.

## Phases and order

A deploy runs these phases, in this order, and reports each one:

| Phase | Blueprint key | What it does |
| --- | --- | --- |
| `core` | `install`, `preferredVersions.omeka` | download, configure and install Omeka S ([`core:*`](../commands/core.md)) |
| `modules` | `modules` | `module:download`, then `module:install` or `module:enable` |
| `themes` | `themes` | `theme:download` |
| `files` | `files` | copy (or unzip) files into the Omeka S directory |
| `vocabularies` | `vocabularies` | `vocabulary:import` |
| `resourceTemplates` | `resourceTemplates` | `resource-template:import` (needs the Common module) |
| `users` | `users` | `user:add` |
| `sites` | `sites` | `site:add`, `site:update` (with `--update`), `site:set-permission` |
| `itemSets` | `itemSets`, `x-omeka-s-cli.itemSets` | [`item-set:import`](../commands/items.md) |
| `items` | `items`, `x-omeka-s-cli.items` | [`item:import`](../commands/items.md), with the item's media |
| `settings` | `settings` | `config:set` |

Vocabularies come before resource templates, so the properties a template uses exist. Users come
before sites, because a site permission names a user. Item sets and items come after sites, so an
item can be added to a site, and item sets come before the items that belong to them. Settings come last, so a module that writes its
defaults when it is installed cannot overwrite them. `files` destinations are relative to the Omeka S
directory (no absolute paths, no `..`), so a file can land inside a module that was just downloaded.

A module's services are only available in a process that starts with the module already active. The
deploy therefore installs every module in a new process of its own, in the order of the blueprint,
and runs the phases from `vocabularies` on in one more process. List a module after the modules it
depends on (Common first); if the order is wrong, Omeka S reports the missing dependency and the
deploy stops.

`--skip` leaves out phases, `--dry-run` lists the actions without performing them. See
[the commands page](../commands/blueprints.md#skip-phases).

## Content

A blueprint can seed an instance with item sets and items, for a demo or a test instance. The shared
format's `itemSets` and `items` take two kinds of entries, and a blueprint can mix them:

- **A few fields, written in the blueprint:** `title`, `description` and `creator` become Dublin Core
  values; an item names its item sets by title and its `sites` by slug (or title).
- **A portable JSON-LD file (`source`)**, one per item set or item, as
  [`item:export`](../commands/items.md) writes it. The entry's `title` is the title in the file: it
  identifies the entry, lets an item name the item set, and is used in messages. An item also takes
  `sites`, which replace the file's `o:site`.

Every item takes `media`, each a `url`: an `http(s)` URL is downloaded by Omeka S, a relative path is
a file next to the blueprint. For media of other ingesters (`html`, `iiif`, `youtube`, ...), the CLI
has its own entries under `x-omeka-s-cli.itemSets` and `x-omeka-s-cli.items`: a `source` or only a
`title` (which becomes the `dcterms:title`; a title-only item also takes its `itemSets`), `sites`, and
`media` that take the same object as `media:add --data`: an `ingester`, a `source`, and whatever else
the ingester takes.

An item's `sites` are slugs or titles, matched without case. When none of them matches a site, the
item goes to the default site, and so does an item without `sites` and without a JSON-LD file. An item
from a JSON-LD file keeps the file's `o:site` unless the entry gives `sites`. Without a default site
(or for a file without `o:site`), Omeka S adds the item to every site that takes new items; `site:add`
switches that on unless you pass `--no-assign-new-items`.

??? example "`content.blueprint.jsonc`"

    ```jsonc
    --8<-- "docs/examples/files/blueprints/content.blueprint.jsonc"
    ```

```bash
--8<-- "docs/examples/blueprints.sh:deploy-content"
```

The shared entries come first, then the `x-omeka-s-cli` entries, each in blueprint order. An item is
created together with its media: if Omeka S rejects a media file, the item is not created either. An
item or item set that already exists (by its `o-ref:id`, else by its title) is skipped, so a deploy can
run again. An item names its item sets by title, and the item set is found by the title in its
JSON-LD file, or in the instance. Validation only sees the blueprint, so it warns about an item set
that the blueprint does not declare; when an item names an item set from a JSON-LD file, give that
entry a `title` equal to the title in its file.

To build the JSON-LD files, curate the content on an instance and export it, one file per item:

```bash
--8<-- "docs/examples/blueprints.sh:export-content"
```

Then list the files as `items` entries, and add the media.

### When an entry fails

An item set or item that cannot be created stops the deploy. These are the errors:

- a missing vocabulary, or an unknown property, class, resource template or data type;
- a media file that cannot be fetched, or that Omeka S rejects;
- a reference that matches no record or more than one: an `o-ref:ref` in a JSON-LD file, or an item
  set that an item names by title.

Content that a deploy can do without, such as sample content on a demo instance, can say
`"onError": "skip"`: the deploy leaves it out with a warning, carries on, and lists the skipped entries
at the end. The exit code is still 0. `"onError": "fail"` is the default.

??? example "`content-skip.blueprint.jsonc`"

    ```jsonc
    --8<-- "docs/examples/files/blueprints/content-skip.blueprint.jsonc"
    ```

```bash
--8<-- "docs/examples/blueprints.sh:deploy-content-skip"
```

```text
Items
Item 'Letter to the mayor' created (id 11).
skipped item 'Harbour sketch': link "o:item_set" to item sets with dcterms:identifier = "set-sketches" not found

Settings — nothing to do
Skipped 1 entry (onError: skip):
  - item 'Harbour sketch': link "o:item_set" to item sets with dcterms:identifier = "set-sketches" not found
Blueprint deployed.
```

A skipped entry is not created, so an entry that refers to it fails in turn, and its own `onError`
decides what happens. For the same reason, a reference must point to an entry listed earlier or to a
record already in the instance: of two items that link to each other, keep the link only in the one
listed later. A record that already exists is not an error, even when its file no longer applies
cleanly, so a blueprint can be deployed again.

## Re-run a deploy

A deploy can be repeated: what already exists is left alone. To apply a blueprint to an installed
instance without reinstalling it, skip the core phase and confirm with `--force`:

```bash
--8<-- "docs/examples/automation/blueprint-deploy.sh:sync"
```

Modules and themes on disk, existing vocabularies, resource templates, users and sites, and existing
permissions are skipped with a note. Settings and files are written every time. With `--update`, the
deploy also replaces modules, themes, vocabularies and resource templates, and updates sites and
permission roles. Users and permissions are never removed: a blueprint adds and updates, it does not
delete. See [Deploy again](../commands/blueprints.md#deploy-again).

## The core phase

The core phase runs whenever you do not skip it, and needs `--base-path`. It:

1. downloads Omeka S into `--base-path`, unless that directory already holds an Omeka S installation.
   It installs the release ZIP of `install.source` when the blueprint gives one, else the release of
   `preferredVersions.omeka`, else the latest release.
2. writes `config/database.ini` from the `--db-*` options, unless the file already configures a
   database (credentials, or another driver's settings).
3. asks `core:status --is-installed` whether Omeka S is installed. If it is, the deploy stops: use
   `--skip core` to deploy onto it, or empty the database with `db:clear` first. If the database can't
   be reached, the deploy stops with the connection error.
4. installs Omeka S with the `title`, `locale` and `timezone` from the blueprint's `install` (defaults
   `Omeka S`, `en_US`, `UTC`) and the administrator from the `--admin-*` options or `install.admin`.

!!! note "`--force` in the core phase is deprecated"
    With `--force`, the core phase still resets an installed instance (it empties the database as
    `db:clear` does), with a warning. This will be removed in 2.0: run `db:clear` first instead.

To reset an instance and deploy the blueprint on a clean database, empty it first:

```bash
--8<-- "docs/examples/automation/blueprint-deploy.sh:reset"
```

!!! warning "A reset deletes all content"
    Items, media, sites, users and settings are gone after a reset. Back up the database first.

A reset keeps the existing `database.ini`, so the `--db-*` options are not needed (given anyway, they
are not used, and the deploy says so).
The files in `modules/` and `themes/` stay; the module and theme phases install them again. Pass
`--admin-password` again: without it, the new administrator gets the password from
`install.admin.password`, else `admin`.

## Share lists between blueprints

Any list in a blueprint (`modules`, `themes`, `files`, `vocabularies`, `resourceTemplates`, `users`,
`sites`, `itemSets`, `items`, and the `settings` list) may contain `{ "$import": "<file or URL>" }`. The entry is replaced by
the entries of the referenced list, in place. The site blueprint above imports this module list:

```jsonc
--8<-- "docs/examples/files/blueprints/shared/modules.jsonc"
```

and this settings file:

```jsonc
--8<-- "docs/examples/files/blueprints/shared/settings.json"
```

A shared list can be validated on its own with `--as`:

```bash
--8<-- "docs/examples/blueprints.sh:validate-partial"
```

References are resolved relative to the file that contains them, may be nested, and may not be
circular. An entry that appears twice in a list (the same module or theme `name`, vocabulary
`namespaceUri`, resource template `label`, user `email`, site `slug`, item set or item `title`,
compared without case) is merged into the first one: the fields of the later entry replace those of
the earlier one, and the entry keeps its first position. An item set or item written once with fields
and once as a JSON-LD file is not merged: the later entry replaces the earlier one, in its position.
`files` entries are never merged, and an entry without its identifying field stays as it is. That lets a blueprint import a shared list and change one field, without changing the
module order:

```jsonc
--8<-- "docs/examples/files/blueprints/library/library.blueprint.jsonc"
```

Here `Sharing` stays second in the list, with the state `download`. The merge is shallow: a field
given again (a site's `permissions`, for example) is replaced as a whole. When a merge changes a
value, `blueprint:validate` and `blueprint:deploy` print a warning, so an accidental duplicate does
not go unnoticed.

### Reference forms

The blueprint given on the command line, every `$import`, `install.source`, the `source` of `files`,
`vocabularies`, `resourceTemplates`, `modules`, `themes`, `itemSets` and `items`, and a media `url`
accept:

| Form | Example |
| --- | --- |
| Relative path | `./shared/modules.jsonc`, `../shared/modules.jsonc` |
| URL | `https://example.org/blueprints/site.blueprint.jsonc` |
| GitHub file URL | `https://github.com/owner/repo/blob/main/site.blueprint.jsonc` |
| GitHub short form | `gh:owner/repo@main:site.blueprint.jsonc` |
| GitLab file URL | `https://gitlab.com/group/project/-/blob/main/site.blueprint.jsonc` |
| GitLab short form | `gl:group/project@main:site.blueprint.jsonc` |

GitHub and GitLab file URLs are turned into raw download URLs; GitLab URLs are recognised by their
`/-/blob/` segment, so self-hosted GitLab works too. In the short forms, `@<branch, tag or commit>` is
optional (default: `HEAD`); `gl:` always means gitlab.com. A blueprint fetched from a URL resolves its
relative references against that URL, so a blueprint in a repository can import its neighbours. Only
public files can be fetched. Only modules and themes take a git repository; other fields need a single
file. A URL with a user name and password in it (`https://user:password@…`) works, but the CLI prints
it as `https://***@…`; a token in the query string is printed as it is.

### Relative paths

A relative path resolves against the file that declares it: the blueprint, or the file that imports
it. Write it with `./`; a path without it works too, unless it starts like a URL scheme (`notes:` in
`./notes:1.json`). Relative paths are URL references, as in a web page:

- `%`, `#` and `?` must be percent-encoded (`notes%231.pdf`); an unencoded `#` or `?` is an error;
- `My%20File.pdf` and `My File.pdf` both name the file `My File.pdf`;
- `\` separates folders, like `/`; an encoded separator (`%2F`, `%5C`) is an error;
- a `%` that does not start an escape (`100%.pdf`), an escape that does not decode to UTF-8 (`%FF`) and
  a control character (raw or encoded, such as `%00`) are errors.

A value that starts with whitespace, an absolute path (`/etc/…`, `C:\…`) and a URL scheme other than
`http(s)://`, `gh:`, `gl:` or `git@host:` (such as `file:`, `php://` or `ftp://`) is rejected.

### Local references stay inside the root

A blueprint must not be able to read any file on the server it is deployed on. A relative path must
stay inside the blueprint root: the directory of the blueprint given on the command line (or, for a
blueprint loaded from a URL, its folder URL). `..` may go back up to the root, not beyond, also when it
is written `%2e%2e` or with `\`. A file imported by an absolute URL or by `gh:`/`gl:` has its own
folder as root; a file imported by a relative path keeps the root of the file that imports it. The
library blueprint above imports `../shared/modules.jsonc`, outside its own directory, so it needs
`--root`:

```bash
--8<-- "docs/examples/blueprints.sh:validate-root"
```

`--root` works the same on `blueprint:deploy`. The path on the command line is not checked: it may be
absolute. `--root` takes a local directory only: a blueprint loaded from a URL or `gh:`/`gl:` keeps its
folder URL as root, and `--root` with it is an error. The same rules apply to the configuration files
of `item:import`, `media:add` and `vocabulary:import`, see
[Refer to files](../usage.md#refer-to-files).

## Capture an existing instance

`blueprint:export` writes a blueprint from a running instance, to reproduce it elsewhere or to start
a blueprint from. It covers modules, themes, vocabularies and sites (and, on request, site permissions
with their users), not settings or resource templates yet. See
[Export an instance](../commands/blueprints.md#export-an-instance).

## Keep secrets out of the blueprint

The database password and the administrator password are command-line options, so the blueprint can
go into version control. `install.admin.password` and the `password` of a user are stored in the
blueprint in clear text: a blueprint that contains them is a secret itself. Leave them out, and set
the passwords with `--admin-password` and [`user:update-password`](../commands/users.md) (or let users
use *Forgot password*).

## Bundle a blueprint for offline deploys

A deploy downloads the Omeka S core, modules, themes and vocabularies from omeka.org, GitHub and
other hosts, so it fails when one of them is down. `blueprint:bundle` downloads all of them once into
one directory, and writes a `blueprint.json` there that only refers to files in that directory:

```bash
--8<-- "docs/examples/blueprints.sh:bundle"
```

```text
bundle/
  blueprint.json                # every $import inlined, every version pinned
  core/omeka-s-4.2.1.zip        # install.source
  modules/Common-3.4.71.zip
  themes/freedom-1.0.7.zip
  vocabularies/coll.ttl
  resource-templates/book.json
  files/logo.png
  item-sets/photographs.jsonld  # itemSets sources
  items/harbour.jsonld          # items sources
  media/harbour.png             # upload media and relative simple media
```

The bundle pins what it downloaded:

- `preferredVersions.omeka` (the latest release if the blueprint had none);
- every module and theme version;
- the format of each vocabulary.

Modules and themes are bundled as their release ZIPs, unchanged. A git or `gh:` source can't be
bundled, because a checkout may need build steps before it can be installed: point its `source` to a
release ZIP (a URL or a path) instead. Add-ons are named after their folder: a module after its
namespace, a repository theme after its repository folder.

Media that are links (`url` media with an `http(s)` URL, `iiif`, `youtube`, `html`, ...) stay links:
a deploy from the bundle still needs the network for them. A media file without an extension gets
one from its Content-Type, because Omeka S checks the extension.

The bundle names the Omeka S release in `install.source`. You can set it in any blueprint, to a
release ZIP path or URL, and the core phase installs from it instead of downloading the release of
`preferredVersions.omeka`; when the ZIP's name gives another version, validation warns. The CLI's
older key for it, `x-omeka-s-cli.install.source`, still works, with a warning; `install.source` wins
when both are given.

Deploy the bundle with `--self-contained`. It refuses a blueprint that still refers to anything
outside its directory: a repository name, a git repository, a URL, or a missing
`install.source`.

```bash
--8<-- "docs/examples/blueprints.sh:deploy-bundle"
```

A bundle can also live in a git repository or on a web server. Deployed from there, for example
`gh:org/infra@v1:bundle/blueprint.json`, it only downloads from that location.

Passwords in the blueprint (`install.admin.password`, user passwords) are copied into the bundle
unchanged. Keep them out of the blueprint and pass them at deploy time instead; see
[Keep secrets out of the blueprint](#keep-secrets-out-of-the-blueprint).

### In a Docker image

There are two ways to use a blueprint in an image.

**Ship the code in the image.** Download the core, modules and themes in a build stage with
[`blueprint:download`](../commands/blueprints.md#download-without-installing). Every container then
runs the same code, and needs no network to start: only a database and a volume for `files/`.
Rebuild the image when the blueprint changes.

```dockerfile
--8<-- "docs/examples/files/blueprints/Dockerfile.download"
```

The image has no database yet. When a container starts, write `config/database.ini`
([`config:create-db-ini`](../commands/core.md#configure-the-database-connection)), and install
Omeka S and the modules on an empty database, for example with `core:install` followed by
`blueprint:deploy --skip core --force`. A file in the blueprint with a destination under `files/` is
hidden by the volume: put such files on the volume instead.

**Deploy a bundle at the first start.** Bundle in a build stage, which has network access. Deploy
when the container starts, once the database is reachable. Only the first start deploys: keep `/var/www/omeka-s` on a volume, and a
later start finds Omeka S installed and only starts the web server.

```dockerfile
--8<-- "docs/examples/files/blueprints/Dockerfile.bundle"
```

## Omeka S Playground

The format started as the blueprint of the [Omeka S Playground](https://github.com/ateeducacion/omeka-s-playground),
and a Playground blueprint deploys with omeka-s-cli as it is. Keys that only one tool understands live
under a top-level `x-` key (`x-playground` for the Playground's landing page and login, for example);
omeka-s-cli ignores them. Compared with the original Playground format, the specification adds
`vocabularies`, `resourceTemplates`, `settings`, `files`, module and theme `version`, the module state
`download`, and `$import`.
