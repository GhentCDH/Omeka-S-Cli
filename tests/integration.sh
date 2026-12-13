#!/usr/bin/env bash
# Integration tests for omeka-s-cli
# Usage: ./tests/integration.sh [-v] [--phar] [--skip <section>...] [--section <section>...]

set -euo pipefail

VERBOSE=0
PASS=0
FAIL=0
SECTION_SKIP=0
HAS_SECTION_FILTER=0
USE_PHAR=0
declare -a FAILURES
declare -a SKIP_SECTIONS
declare -a ONLY_SECTIONS

# ── flags ────────────────────────────────────────────────────────────────────

while [[ $# -gt 0 ]]; do
    case "$1" in
        -v|--verbose) VERBOSE=1 ;;
        --phar) USE_PHAR=1 ;;
        --skip) SKIP_SECTIONS+=("$2"); shift ;;
        --section) ONLY_SECTIONS+=("$2"); HAS_SECTION_FILTER=1; shift ;;
        *) echo "Unknown option: $1"; exit 1 ;;
    esac
    shift
done

# root ignores file permissions (the read-only directory checks would fail) and leaves root-owned
# files in /var/www/omeka-s and /tmp that later runs as uid 1000 can not replace
if [[ $EUID -eq 0 ]]; then
    echo "Do not run the integration tests as root; use uid 1000 (docker exec -u 1000:1000 ...)." >&2
    exit 1
fi

# ── CLI binary ───────────────────────────────────────────────────────────────

BIN="bin/omeka-s-cli"
[[ $USE_PHAR -eq 1 ]] && BIN="bin/omeka-s-cli.phar"

# shellcheck disable=SC2089
PHP="docker exec -u 1000:1000 omeka-s-cli-app-1 php"
if [[ -f /app/omeka-s-cli/$BIN ]]; then
    PHP="php"
fi
CLI="$PHP /app/omeka-s-cli/$BIN"

# ── colors ───────────────────────────────────────────────────────────────────

GREEN='\033[0;32m'
RED='\033[0;31m'
ORANGE='\033[0;33m'
NC='\033[0m'

# ── helpers ──────────────────────────────────────────────────────────────────

section() {
    SECTION_SKIP=0
    if [[ $HAS_SECTION_FILTER -eq 1 ]]; then
        SECTION_SKIP=1
        for s in "${ONLY_SECTIONS[@]+"${ONLY_SECTIONS[@]}"}"; do
            if [[ "${s,,}" == "${1,,}" ]]; then SECTION_SKIP=0; break; fi
        done
    fi
    for s in "${SKIP_SECTIONS[@]+"${SKIP_SECTIONS[@]}"}"; do
        if [[ "${s,,}" == "${1,,}" ]]; then SECTION_SKIP=1; break; fi
    done
    echo ""
    if [[ $SECTION_SKIP -eq 1 ]]; then
        echo "── $1 (skipped) ─────────────────────────────────────────"
    else
        echo "── $1 ──────────────────────────────────────────────────────"
    fi
}

# run "description" <command and args>  — execute silently, ignore result
run() {
    if [[ $SECTION_SKIP -eq 1 ]]; then return; fi
    local desc="$1"; shift
    "$@" > /dev/null 2>&1 || true
    if [[ $VERBOSE -eq 1 ]]; then echo "  run   $desc"; fi
}

# assert_success "description" <command and args>
assert_success() {
    if [[ $SECTION_SKIP -eq 1 ]]; then return; fi
    local desc="$1"; shift
    local output
    if output=$("$@" 2>&1); then
        PASS=$((PASS + 1))
        echo -e "  ${GREEN}PASS${NC}  $desc"
        if [[ $VERBOSE -eq 1 ]]; then echo "$output" | sed 's/^/        /'; fi
    else
        FAIL=$((FAIL + 1))
        FAILURES+=("$desc")
        echo -e "  ${RED}FAIL${NC}  $desc"
        echo "$output" | sed 's/^/        /'
    fi
}

# assert_fail "description" <command and args>
assert_fail() {
    if [[ $SECTION_SKIP -eq 1 ]]; then return; fi
    local desc="$1"; shift
    local output
    if output=$("$@" 2>&1); then
        FAIL=$((FAIL + 1))
        FAILURES+=("$desc  [expected failure, but succeeded]")
        echo -e "  ${RED}FAIL${NC}  $desc  (expected failure, but succeeded)"
        if [[ $VERBOSE -eq 1 ]]; then echo "$output" | sed 's/^/        /'; fi
    else
        PASS=$((PASS + 1))
        echo -e "  ${ORANGE}XFAIL${NC} $desc"
        if [[ $VERBOSE -eq 1 ]]; then echo "$output" | sed 's/^/        /'; fi
    fi
}

# assert_output_contains "description" "needle" <command and args>
assert_output_contains() {
    if [[ $SECTION_SKIP -eq 1 ]]; then return; fi
    local desc="$1"; local needle="$2"; shift 2
    local output
    output=$("$@" 2>&1) || true
    if echo "$output" | grep -q "$needle"; then
        PASS=$((PASS + 1))
        echo -e "  ${GREEN}PASS${NC}  $desc"
        if [[ $VERBOSE -eq 1 ]]; then echo "$output" | sed 's/^/        /'; fi
    else
        FAIL=$((FAIL + 1))
        FAILURES+=("$desc  [output did not contain: $needle]")
        echo -e "  ${RED}FAIL${NC}  $desc  (output did not contain: '$needle')"
        echo "$output" | sed 's/^/        /'
    fi
}

# assert_output_is "description" "expected" <command and args>
# Compares stdout only (the data); messages go to stderr. To compare messages, redirect them
# yourself, e.g. bash -c "... 2>&1".
assert_output_is() {
    if [[ $SECTION_SKIP -eq 1 ]]; then return; fi
    local desc="$1"; local expected="$2"; shift 2
    local output
    output=$("$@" 2>/dev/null) || true
    if [[ "$output" == "$expected" ]]; then
        PASS=$((PASS + 1))
        echo -e "  ${GREEN}PASS${NC}  $desc"
        if [[ $VERBOSE -eq 1 ]]; then echo "$output" | sed 's/^/        /'; fi
    else
        FAIL=$((FAIL + 1))
        FAILURES+=("$desc  [expected: '$expected', got: '$output']")
        echo -e "  ${RED}FAIL${NC}  $desc"
        echo "        expected: $expected"
        echo "        got:      $output"
    fi
}

summary() {
    echo ""
    echo "────────────────────────────────────────────────────────────"
    if [[ $FAIL -eq 0 ]]; then
        echo -e "  Results: ${GREEN}$PASS passed${NC}, $FAIL failed"
    else
        echo -e "  Results: $PASS passed, ${RED}$FAIL failed${NC}"
    fi
    if [[ $FAIL -gt 0 ]]; then
        echo ""
        echo "  Failed tests:"
        for f in "${FAILURES[@]+"${FAILURES[@]}"}"; do
            echo -e "    ${RED}-${NC} $f"
        done
    fi
    echo "────────────────────────────────────────────────────────────"
    [[ $FAIL -eq 0 ]]
}

# ── setup ────────────────────────────────────────────────────────────────────

# setup_error "message" [output]  — the environment is not ready: report and stop the run
setup_error() {
    echo -e "  ${RED}ERROR${NC} $1" >&2
    if [[ -n "${2:-}" ]]; then echo "$2" | sed 's/^/        /' >&2; fi
    echo "" >&2
    echo "  Setup could not prepare a fresh instance; stopping, every section needs one." >&2
    exit 1
}

# drop the database and empty the Omeka S directory (hidden entries included). This prepares the
# environment and tests nothing, so it is not counted: a failure stops the run with the reason
# instead of failing every test after it.
reset_instance() {
    local output
    if [[ ! -d /var/www/omeka-s ]]; then
        setup_error "/var/www/omeka-s does not exist; run the tests in the dev container (docker exec -u 1000:1000 omeka-s-cli-app-1 /app/omeka-s-cli/tests/integration.sh)"
    fi
    output=$(mysql -u root -proot -h db -e 'DROP DATABASE IF EXISTS omeka; CREATE DATABASE omeka' 2>&1) \
        || setup_error "could not recreate the database omeka" "$output"
    # a read-only directory left by an interrupted run can not be emptied: restore write access first
    chmod -R u+rwX /var/www/omeka-s 2>/dev/null || true
    output=$(find /var/www/omeka-s -mindepth 1 -delete 2>&1) \
        || setup_error "could not empty /var/www/omeka-s; for files owned by another user run: docker exec omeka-s-cli-app-1 chown -R 1000:1000 /var/www/omeka-s" "$output"
    echo "  done  database omeka recreated, /var/www/omeka-s emptied"
}

section "Setup"

if [[ $SECTION_SKIP -eq 0 ]]; then reset_instance; fi

echo ""
cd /var/www/omeka-s || exit

assert_success "core:download version 4.1.1"         $CLI core:download /var/www/omeka-s 4.1.1
assert_success "config:create-db-ini"         $CLI config:create-db-ini --username omeka --password omeka --host db --dbname omeka
assert_success "core:install"                $CLI core:install
assert_success "core:status --is-installed"           $CLI core:status --is-installed

# without an installed instance every later test fails for the same reason
if [[ $SECTION_SKIP -eq 0 && $FAIL -gt 0 ]]; then
    echo ""
    echo -e "  ${RED}Setup failed${NC}: the other sections need the installed instance; stopping."
    summary || true
    exit 1
fi

# the shipped PHAR must not prefix the extension contracts (not needed by the other sections)
if [[ $USE_PHAR -eq 1 ]]; then
    assert_success "the PHAR keeps the extension contracts unprefixed" \
        $PHP /app/omeka-s-cli/tests/phar-extension-check.php /app/omeka-s-cli/bin/omeka-s-cli.phar
fi

# ── core ─────────────────────────────────────────────────────────────────────

section "Core"
assert_output_is "core:version shows version" "4.1.1"  $CLI core:version
assert_output_contains "core:status is 'installed'" "installed"   $CLI core:status
assert_fail "core:upgrade to nonexistent version fails" $CLI core:upgrade 9.9.9
# an interrupted run can leave the backup directory read-only (see below): restore write access first
run              "clear core backups of earlier runs"                   bash -c "chmod -R u+rwX ~/.omeka-s-cli/backups/core 2>/dev/null; rm -rf ~/.omeka-s-cli/backups/core"
run              "make .htaccess read-only (the reported failure)"   chmod 0444 /var/www/omeka-s/.htaccess
assert_success   "core:update to 4.2.1 replaces a read-only .htaccess"  $CLI core:update 4.2.1 --backup
assert_output_is "core:version after update" "4.2.1"                  $CLI core:version
# the database is behind the new code until core:migrate (#240)
assert_output_contains "core:status is 'needs_migration'" "needs_migration"   $CLI core:status
assert_output_is "core:version --installed is still the previous version" "4.1.1"  $CLI core:version --installed
assert_output_contains "module:list is refused while migrations are pending" "core:migrate"  $CLI module:list
assert_fail      "user:list is refused while migrations are pending"   $CLI user:list
assert_fail      "vocabulary:list is refused while migrations are pending (#242)"  $CLI vocabulary:list
assert_success   "the backup holds the old core" \
    bash -c "ls ~/.omeka-s-cli/backups/core/4.1.1/*/application/Module.php"
assert_success   "no staging directory is left behind" \
    bash -c "! ls -d /var/www/omeka-s/.omeka-s-cli-update-* /var/www/.omeka-s-cli-update-* 2>/dev/null"
assert_success   "config/database.ini is untouched"                    grep -q 'dbname = "omeka"' /var/www/omeka-s/config/database.ini
assert_fail      "core:update --stage-dir on another filesystem fails before the download" \
    $CLI core:update 4.2.1 --force --stage-dir /dev/shm
run              "make a stage directory on the Omeka S filesystem"      bash -c "rm -rf /var/www/omeka-s/logs/osc-stage && mkdir /var/www/omeka-s/logs/osc-stage"
assert_success   "core:update --stage-dir stages there"                 $CLI core:update 4.2.1 --force --stage-dir /var/www/omeka-s/logs/osc-stage
assert_success   "the stage directory is empty again"                   bash -c "test -z \"\$(ls -A /var/www/omeka-s/logs/osc-stage)\""
run              "remove the stage directory"                            rm -rf /var/www/omeka-s/logs/osc-stage
# a staging directory left behind is reported, also under --quiet, with exit code 0
run              "make the core backup directory read-only"              bash -c "mkdir -p ~/.omeka-s-cli/backups/core && chmod 0555 ~/.omeka-s-cli/backups/core"
assert_success   "core:update --quiet reports a staging directory it had to keep (exit 0)" \
    bash -c "out=\$($CLI core:update 4.2.1 --force --backup --quiet 2>&1) && echo \"\$out\" | grep -q 'was left behind'"
run              "make the core backup directory writable again"         bash -c "chmod 0755 ~/.omeka-s-cli/backups/core"
assert_success   "the next core:update --quiet reports the leftover (exit 0)" \
    bash -c "out=\$($CLI core:update 4.2.1 --force --quiet 2>&1) && echo \"\$out\" | grep -q 'was left at'"
run              "remove the leftover staging directories"               bash -c "rm -rf /var/www/omeka-s/.omeka-s-cli-update-* /var/www/.omeka-s-cli-update-*"
assert_success   "core:update --migrate --quiet prints nothing when all goes well" \
    bash -c "set -o pipefail; bytes=\$($CLI core:update 4.2.1 --force --migrate --quiet 2>&1 | wc -c) && test \"\$bytes\" -eq 0"
assert_success   "core:update --migrate leaves Omeka S ready"           $CLI core:status --is-ready
assert_output_is "core:migrate records the installed version (#241)" "4.2.1"  $CLI core:version --installed
assert_success   "module:list works again"                              $CLI module:list
assert_success "core:migrate --quiet prints nothing" \
    bash -c "set -o pipefail; bytes=\$($CLI core:migrate --quiet 2>&1 | wc -c) && test \"\$bytes\" -eq 0"
assert_success "core:download --quiet prints nothing" \
    bash -c "set -o pipefail; rm -rf ~/osc-quiet-download; bytes=\$($CLI core:download ~/osc-quiet-download 4.2.1 --create-destination --quiet 2>&1 | wc -c) && test \"\$bytes\" -eq 0 && test -f ~/osc-quiet-download/application/Module.php"
run            "remove the quiet download"   bash -c "rm -rf ~/osc-quiet-download"

cd /var/www || exit
assert_output_is "core:version from cwd /var/www with relative base path ./omeka-s" "4.2.1"  $CLI core:version --base-path ./omeka-s

cd /var/www/omeka-s/application/src || exit
assert_output_is "core:version from cwd /var/www/omeka-s/application/src" "4.2.1" $CLI core:version

cd /var/www/omeka-s

# ── extension commands ───────────────────────────────────────────────────────

section "Extensions"
EXT_FIXTURES=/app/omeka-s-cli/tests/fixtures/modules
EXT_MODULES="/var/www/omeka-s/modules/CliTestModule /var/www/omeka-s/modules/CliTestFuture"
run "remove the test modules of an earlier run" \
    bash -c "$CLI module:delete CliTestModule --force; $CLI module:delete CliTestFuture --force; rm -rf $EXT_MODULES"
run "copy the test modules into modules/"   cp -r $EXT_FIXTURES/CliTestModule $EXT_FIXTURES/CliTestFuture /var/www/omeka-s/modules/
run "install CliTestModule"                 $CLI module:install CliTestModule
run "install CliTestFuture"                 $CLI module:install CliTestFuture

assert_output_contains "the command list shows an extension command" "cli-test:hello"   $CLI
assert_output_contains "an extension command has its own --help" "<name>"               $CLI cli-test:hello --help
assert_success "an extension command's data on stdout is pure JSON" \
    bash -c "$CLI cli-test:hello Ada --json 2>/dev/null | jq -e '.[0].name == \"Ada\"'"
assert_output_contains "its info() goes to stderr at the default verbosity" "Greeting Ada" \
    bash -c "$CLI cli-test:hello Ada --json 2>&1 >/dev/null"
assert_output_contains "a missing class is left out with a warning on stderr" \
    "Module CliTestModule: CliTestModule.Cli.Missing is left out: the class does not exist" \
    bash -c "$CLI cli-test:hello Ada --json 2>&1 >/dev/null"
assert_output_contains "a command with a built-in prefix is left out with a warning" \
    "is left out: its prefix 'module:' belongs to omeka-s-cli's own commands" \
    bash -c "$CLI cli-test:hello Ada --json 2>&1 >/dev/null"
assert_success "-q leaves stderr empty" \
    bash -c "test -z \"\$($CLI cli-test:hello Ada -q 2>&1 >/dev/null)\""
assert_output_contains "-vv shows its debug()" "Counting items" \
    bash -c "$CLI cli-test:hello Ada -vv 2>&1 >/dev/null"
assert_success "its debug() is hidden at the default verbosity" \
    bash -c "! $CLI cli-test:hello Ada 2>&1 >/dev/null | grep -q 'Counting items'"
assert_success "--offline reaches the command" \
    bash -c "$CLI cli-test:hello Ada --offline --json 2>/dev/null | jq -e '.[0].offline == true'"
assert_success "without --offline the command is online" \
    bash -c "$CLI cli-test:hello Ada --json 2>/dev/null | jq -e '.[0].offline == false'"
assert_success "its exit code is passed through" \
    bash -c "$CLI cli-test:fail; test \$? -eq 3"
assert_success "-b after the name, from /tmp" \
    bash -c "cd /tmp && $CLI cli-test:hello Ada -b /var/www/omeka-s --json 2>/dev/null | jq -e '.[0].name == \"Ada\"'"
assert_success "--base-path= after the name, from /tmp" \
    bash -c "cd /tmp && $CLI cli-test:hello Ada --base-path=/var/www/omeka-s --json 2>/dev/null | jq -e '.[0].name == \"Ada\"'"
assert_success "-b before the name, from /tmp" \
    bash -c "cd /tmp && $CLI -b /var/www/omeka-s cli-test:hello Ada --json 2>/dev/null | jq -e '.[0].name == \"Ada\"'"
assert_fail "a command whose module needs a future extension API is not found"   $CLI cli-future:run
assert_success "and the not-found message says why" \
    bash -c "$CLI cli-future:run 2>&1 | grep -qE 'cli-future:run is provided by module CliTestFuture, but is left out: it needs extension API \\^99; this omeka-s-cli provides [0-9]+\\.[0-9]+\\.[0-9]+'"

assert_fail "--skip-extensions: an extension command is not found"   $CLI cli-test:hello Ada --skip-extensions
assert_output_contains "--skip-extensions: the not-found message says why" "Extension commands are off" \
    $CLI cli-test:hello Ada --skip-extensions
assert_output_contains "OMEKA_S_CLI_SKIP_EXTENSIONS=1: the not-found message says why" "Extension commands are off" \
    env OMEKA_S_CLI_SKIP_EXTENSIONS=1 $CLI cli-test:hello Ada
assert_success "--skip-extensions: a typo of a built-in gets no note about extension commands" \
    bash -c "! $CLI lst --skip-extensions 2>&1 | grep -q 'Extension commands'"
assert_success "--skip-extensions: the command list lacks extension commands" \
    bash -c "out=\$($CLI --skip-extensions 2>/dev/null) && echo \"\$out\" | grep -q module:list && ! echo \"\$out\" | grep -q cli-test:hello"

# an unreachable database must not hold the command list for pdo_mysql's 30 s: omeka-s-cli caps the
# connect timeout at 5 s (OmekaInstanceFactory::CONNECT_TIMEOUT); 15 s leaves room to start Omeka S
run "back up database.ini"   cp /var/www/omeka-s/config/database.ini /tmp/osc-extensions-database.ini
run "point database.ini at an unreachable host" \
    sed -i 's/^host *=.*/host = "10.255.255.1"/' /var/www/omeka-s/config/database.ini
assert_success "unreachable database: the command list shows the built-ins, in time, without Omeka's error page" \
    bash -c "out=\$(timeout 15 $CLI 2>/dev/null) && echo \"\$out\" | grep -q module:list && ! echo \"\$out\" | grep -qi '<html'"
assert_output_contains "unreachable database: an extension command says why it is missing" \
    "Extension commands could not be loaded" \
    timeout 15 $CLI cli-test:hello Ada
assert_success "unreachable database: --debug shows where loading failed" \
    bash -c "timeout 15 $CLI cli-test:hello Ada --debug 2>&1 | grep -q '^#0 '"
run "restore database.ini"   cp /tmp/osc-extensions-database.ini /var/www/omeka-s/config/database.ini

assert_success "outside an Omeka S the command list shows the built-ins only" \
    bash -c "out=\$(cd /tmp && $CLI 2>/dev/null) && echo \"\$out\" | grep -q module:list && ! echo \"\$out\" | grep -q cli-test:hello"

run "disable CliTestModule"   $CLI module:disable CliTestModule
assert_fail "a disabled module's command is not found"   $CLI cli-test:hello Ada
run "enable CliTestModule"    $CLI module:enable CliTestModule
assert_success "enabled again, its command runs"   $CLI cli-test:hello Ada

# the Modules section starts from the modules it installs itself
run "remove the test modules" \
    bash -c "$CLI module:delete CliTestModule --force; $CLI module:delete CliTestFuture --force; rm -rf $EXT_MODULES /tmp/osc-extensions-database.ini"

# ── modules ──────────────────────────────────────────────────────────────────

section "Modules"

# get module:list output in json and test it has zero modules
assert_output_is "module:list lists zero modules" "0"   bash -c "$CLI module:list --json | jq '. | length'"

# repositories and search (read-only, no state involved)
assert_output_contains "module:repositories lists omeka.org" "omeka.org"   $CLI module:repositories
assert_output_is "module:repositories --json lists two repositories" "2"   bash -c "$CLI module:repositories --json | jq '. | length'"
assert_success "module:search common"   $CLI module:search common
assert_success "module:search common --json returns results"   bash -c "$CLI module:search common --json | jq -e '. | length > 0'"
assert_success "module:search --repository omeka.org"   $CLI module:search advanced --repository omeka.org
assert_success "module:search --unregistered (modules not on omeka.org)"   bash -c "$CLI module:search --unregistered --json | jq -e '. | length > 0'"
assert_success "module:search --refresh (re-fetch repository data)"   $CLI module:search common --refresh
assert_success "module:download common (using repository)"    $CLI module:download common
assert_success "module:download common version 3.4.82 (force download)"    $CLI module:download common:3.4.82 --force

# colour: only in a terminal (the runner has none), unless --color always
ESC=$'\033'
assert_output_is "table data in a pipe has no colour codes" "0"   bash -c "$CLI module:list | grep -c '$ESC'"
assert_output_is "help in a pipe has no colour codes" "0"         bash -c "$CLI module:list --help | grep -c '$ESC'"
assert_success "messages in a file have no colour codes" \
    bash -c "out=\$($CLI module:download common 2>&1 >/dev/null); echo \"\$out\" | grep -q 'already exists' && ! echo \"\$out\" | grep -q '$ESC'"
assert_success "--color always keeps colour in a pipe" \
    bash -c "$CLI module:download common --color always 2>&1 >/dev/null | grep -q '$ESC'"
assert_success "--color always wins over NO_COLOR" \
    bash -c "NO_COLOR=1 $CLI module:download common --color always 2>&1 >/dev/null | grep -q '$ESC'"
assert_fail    "an invalid --color value fails"          $CLI core:version --color sometimes
assert_output_contains "module:status common is 'not_installed'" "not_installed"   $CLI module:status common
assert_success "module:status common --json"    bash -c "$CLI module:status common --json | jq ."
assert_success "module:install common"    $CLI module:install common
run            "clear Common backups of earlier runs"   bash -c "rm -rf ~/.omeka-s-cli/backups/modules/Common"
assert_success "module:update common:3.4.83 --backup (from / with --base-path)"    bash -c "cd / && $CLI module:update common:3.4.83 --backup --base-path /var/www/omeka-s"
assert_success "module:update --backup keeps the old copy"    bash -c "ls -d ~/.omeka-s-cli/backups/modules/Common/*/config"
assert_output_contains "module:status common is 'needs_upgrade'" "needs_upgrade"   $CLI module:status common
assert_success "module:upgrade common"    $CLI module:upgrade common
assert_output_is "module:list returns one module" "1"   bash -c "$CLI module:list --json  | jq '. | length'"
assert_success "module:uninstall common"    $CLI module:uninstall common
assert_success "module:delete common"    $CLI module:delete common
assert_success "module:download common:3.4.82 --install (from / with --base-path)"    bash -c "cd / && $CLI module:download common:3.4.82 --install --base-path /var/www/omeka-s"
assert_success "module:update common --upgrade (update to latest version and upgrade)" $CLI module:update common --upgrade

assert_success "module:download log (from zip release, install)"       $CLI module:download https://github.com/Daniel-KM/Omeka-S-module-Log/releases/download/3.4.36/Log-3.4.36.zip --install
assert_output_is "verify log module is outdated" "1"   bash -c "$CLI module:list --outdated --json | jq '. | length'"

# offline mode: no repository lookups, the installed modules are still listed
assert_output_is "module:list --offline --json lists the same modules" "2" \
    bash -c "$CLI module:list --offline --json | jq '. | length'"
assert_success "module:list --offline --json has no version update info" \
    bash -c "$CLI module:list --offline --json | jq -e 'all(.[]; .latestVersion == null and .updateAvailable == null)'"
assert_success "module:list --offline matches online apart from the update info" \
    bash -c "diff <($CLI module:list --json | jq -S 'map(del(.latestVersion, .updateAvailable))') <($CLI module:list --offline --json | jq -S 'map(del(.latestVersion, .updateAvailable))')"
assert_success "OMEKA_S_CLI_OFFLINE=1 module:list --json has no version update info" \
    bash -c "OMEKA_S_CLI_OFFLINE=1 $CLI module:list --json | jq -e 'length == 2 and all(.[]; .latestVersion == null)'"
assert_output_contains "module:list --offline (table) says the latest versions were not checked" "Offline: latest versions not checked" \
    $CLI module:list --offline
assert_success "module:list --offline (table) prints no repository warning" \
    bash -c "! $CLI module:list --offline 2>&1 | grep -qi 'unavailable'"
assert_fail    "module:list --offline --outdated fails" $CLI module:list --offline --outdated
assert_fail    "module:search --offline fails" $CLI module:search common --offline
assert_success "module:download common --offline: already on disk, warns and exits 0" \
    bash -c "out=\$($CLI module:download common --offline 2>&1) && echo \"\$out\" | grep -q 'already exists'"
assert_output_contains "module:download --offline of a module not on disk fails" "Offline mode" \
    $CLI module:download nonexistent-module-xyz --offline
assert_fail    "module:download --offline of a module not on disk exits non-zero" $CLI module:download nonexistent-module-xyz --offline
assert_success "module:download --offline from a zip release still works" \
    $CLI module:download https://github.com/Daniel-KM/Omeka-S-module-Log/releases/download/3.4.36/Log-3.4.36.zip --offline --force
assert_fail    "module:update --all --offline fails" $CLI module:update --all --offline
assert_fail    "module:download nonexistent-module-xyz"   $CLI module:download nonexistent-module-xyz --install
assert_output_contains "a failed download step ends with 'failed'" "\.\.\. failed" \
    bash -c "NO_COLOR=1 $CLI module:download https://example.invalid/missing.zip 2>&1; true"

assert_success "module:download customvocab --install (from git repo)"             $CLI module:download https://github.com/omeka-s-modules/CustomVocab.git --install
assert_success "module:download AdvancedResourceTemplate --install (outdated version)"    $CLI module:download advancedresourcetemplate:3.4.51 --install
assert_success "module:download NdeTermennetwerk --install (outdated version)"    $CLI module:download NdeTermennetwerk:1.3.0 --install
assert_success "module:download ValueSuggest --install (latest version)"             $CLI module:download valuesuggest --install

assert_success "update and upgrade all outdated modules" $CLI module:update --all --upgrade
assert_output_is "verify no outdated modules" "0"   bash -c "$CLI module:list --outdated --json | jq '. | length'"

assert_fail    "module:delete customvocab (can't delete installed module)"   $CLI module:delete customvocab
assert_success "module:delete customvocab --force"  $CLI module:delete customvocab --force
assert_fail "module:status customvocab (module must not be found)"    $CLI module:status customvocab

# a local zip release (built from the git repository, as a release zip would be)
if [[ $SECTION_SKIP -eq 0 ]]; then
    rm -rf /tmp/osc-zips && mkdir -p /tmp/osc-zips
    git clone -q --depth 1 https://github.com/omeka-s-modules/CustomVocab.git /tmp/osc-zips/CustomVocab
    (cd /tmp/osc-zips && zip -qr CustomVocab.zip CustomVocab)
fi
assert_success "module:download customvocab (from a local zip release)"   $CLI module:download /tmp/osc-zips/CustomVocab.zip
assert_output_contains "module:status customvocab is 'not_installed'" "not_installed"   $CLI module:status customvocab
assert_fail    "module:download from a missing local zip fails"           $CLI module:download /tmp/osc-zips/Missing.zip
assert_success "module:delete customvocab (downloaded from a local zip)"  $CLI module:delete customvocab

assert_success    "module:disable AdvancedResourceTemplate"   $CLI module:disable AdvancedResourceTemplate
assert_success    "module:enable AdvancedResourceTemplate"   $CLI module:enable AdvancedResourceTemplate
assert_success    "module:disable AdvancedResourceTemplate"   $CLI module:disable AdvancedResourceTemplate

assert_output_is "verify 1 module is inactive" "1"   bash -c "$CLI module:list --not-active --json | jq '. | length'"

assert_success "module:uninstall --not-active"  $CLI module:uninstall --not-active

assert_output_is "verify 1 module is not installed" "1"   bash -c "$CLI module:list --not-installed --json | jq '. | length'"

assert_success    "module:uninstall NdeTermennetwerk"   $CLI module:uninstall NdeTermennetwerk
assert_success    "module:uninstall ValueSuggest"   $CLI module:uninstall ValueSuggest

assert_success "module:delete --not-installed"   $CLI module:delete --not-installed
assert_output_is "verify 0 modules are not installed" "0"   bash -c "$CLI module:list --not-installed --json | jq '. | length'"

# ── module option guards ─────────────────────────────────────────────────────
# every bulk command needs exactly one selector: a module id, or a bulk flag

assert_fail "module:enable without module id or --all fails"                  $CLI module:enable
assert_fail "module:install without module id or --all fails"                 $CLI module:install
assert_fail "module:disable with both module id and --all fails"              $CLI module:disable common --all
assert_fail "module:upgrade with both module id and --all fails"              $CLI module:upgrade common --all
assert_fail "module:update without module id or --all fails"                $CLI module:update
assert_fail "module:delete with both module id and --not-installed fails"     $CLI module:delete common --not-installed
assert_fail "module:uninstall with both --all and --not-active fails"         $CLI module:uninstall --all --not-active

# ── dry runs ─────────────────────────────────────────────────────────────────
# a dry run must report the work and change nothing at all
# state at this point: common and log, both active

assert_output_contains "module:disable --all --dry-run reports two modules" "2 module(s) would be disabled"   $CLI module:disable --all --dry-run
assert_output_is "dry run disabled nothing" "0"   bash -c "$CLI module:list --not-active --json | jq '. | length'"

assert_output_contains "module:uninstall --all --dry-run reports two modules" "2 module(s) would be uninstalled"   $CLI module:uninstall --all --dry-run
assert_output_is "dry run uninstalled nothing" "0"   bash -c "$CLI module:list --not-installed --json | jq '. | length'"

assert_output_contains "module:disable common --dry-run reports one module" "would be disabled"   $CLI module:disable common --dry-run
assert_output_is "dry run left common active" "active"   bash -c "$CLI module:status common --json | jq -r '.[0].state'"

assert_output_contains "module:enable --all --dry-run with nothing to do" "No modules to enable."   $CLI module:enable --all --dry-run

# ── bulk enable and disable ──────────────────────────────────────────────────

assert_success "module:disable --all"   $CLI module:disable --all
assert_output_is "all modules are inactive" "2"   bash -c "$CLI module:list --not-active --json | jq '. | length'"
assert_success "module:enable --all"   $CLI module:enable --all
assert_output_is "no modules are inactive" "0"   bash -c "$CLI module:list --not-active --json | jq '. | length'"
assert_output_is "both modules are active" "2"   bash -c "$CLI module:list --active --json | jq '. | length'"

# ── bulk install ─────────────────────────────────────────────────────────────

assert_success "module:download customvocab (without installing)"   $CLI module:download customvocab
assert_success "module:download numericdatatypes (without installing)"   $CLI module:download numericdatatypes
assert_output_is "two modules are downloaded but not installed" "2"   bash -c "$CLI module:list --not-installed --json | jq '. | length'"

assert_output_contains "module:install --all --dry-run reports two modules" "2 module(s) would be installed"   $CLI module:install --all --dry-run
assert_output_is "dry run installed nothing" "2"   bash -c "$CLI module:list --not-installed --json | jq '. | length'"

assert_success "module:install --all"   $CLI module:install --all
assert_output_is "no modules are left uninstalled" "0"   bash -c "$CLI module:list --not-installed --json | jq '. | length'"

# ── bulk update and upgrade ──────────────────────────────────────────────────

assert_success "module:download AdvancedResourceTemplate:3.4.51 --install (outdated fixture)"   $CLI module:download advancedresourcetemplate:3.4.51 --install --force
assert_output_is "one module is outdated" "1"   bash -c "$CLI module:list --outdated --json | jq '. | length'"

assert_output_contains "module:update --all --dry-run reports one module" "1 module(s) would be updated"   $CLI module:update --all --dry-run
assert_output_is "dry run updated nothing" "1"   bash -c "$CLI module:list --outdated --json | jq '. | length'"

assert_success "module:update --all (without --upgrade)"   $CLI module:update --all
assert_output_is "the updated module needs an upgrade" "1"   bash -c "$CLI module:list --needs-upgrade --json | jq '. | length'"

assert_output_contains "module:upgrade --all --dry-run reports one module" "1 module(s) would be upgraded"   $CLI module:upgrade --all --dry-run
assert_output_is "dry run upgraded nothing" "1"   bash -c "$CLI module:list --needs-upgrade --json | jq '. | length'"

assert_success "module:upgrade --all"   $CLI module:upgrade --all
assert_output_is "no modules need an upgrade" "0"   bash -c "$CLI module:list --needs-upgrade --json | jq '. | length'"

# ── output modes ─────────────────────────────────────────────────────────────

assert_output_contains "module:list --csv has a csv header" "id,name,state"   $CLI module:list --csv
assert_output_contains "module:list --extended shows the module path" "Path"   $CLI module:list --extended
assert_output_is "module:download --quiet prints nothing" ""   bash -c "$CLI module:download common --force --quiet 2>&1"
# the backup is written to $HOME/.omeka-s-cli/backups/modules on the machine running the CLI
assert_success "module:download --backup keeps the previous version"   $CLI module:download common --force --backup

# ── bulk uninstall and delete, restoring the fixture for later sections ──────

assert_success "module:uninstall --all"   $CLI module:uninstall --all
assert_output_is "no modules are installed" "0"   bash -c "$CLI module:list --active --json | jq '. | length'"

assert_output_contains "module:delete --not-installed --dry-run reports the modules" "module(s) would be deleted"   $CLI module:delete --not-installed --dry-run
assert_success "module:delete --not-installed"   $CLI module:delete --not-installed
assert_output_is "no modules remain" "0"   bash -c "$CLI module:list --json | jq '. | length'"

# later sections need common and log installed and active
assert_success "reinstall common"   $CLI module:download common --install
assert_success "reinstall log"   $CLI module:download log --install
assert_output_is "common and log are active again" "2"   bash -c "$CLI module:list --active --json | jq '. | length'"

# --ignore-not-found: a script that wants a module gone should not stop because it never was there

assert_fail    "module:uninstall on an unknown module fails"                  $CLI module:uninstall ghostmod
assert_success "module:uninstall --ignore-not-found skips an unknown module"  $CLI module:uninstall ghostmod --ignore-not-found
assert_fail    "module:delete on an unknown module fails"                     $CLI module:delete ghostmod
assert_success "module:delete --ignore-not-found skips an unknown module"     $CLI module:delete ghostmod --ignore-not-found
assert_fail    "module:disable on an unknown module fails"                    $CLI module:disable ghostmod
assert_success "module:disable --ignore-not-found skips an unknown module"    $CLI module:disable ghostmod --ignore-not-found
assert_fail    "--ignore-not-found does not replace --force on module:delete" $CLI module:delete common --ignore-not-found
assert_output_is "the modules are untouched by the skips" "2"   bash -c "$CLI module:list --active --json | jq '. | length'"

# modules Omeka S can not uninstall: module:delete --force removes their database registration
# (CSSEditor has no tables of its own, so reinstalling it afterwards is safe)

run            "remove a CSSEditor left by an earlier run"   $CLI module:delete csseditor --force --ignore-not-found
assert_success "module:download csseditor --install"   $CLI module:download csseditor --install
run            "remove the CSSEditor folder by hand"   rm -rf /var/www/omeka-s/modules/CSSEditor
assert_output_contains "module:status csseditor is 'not_found'" "not_found"   $CLI module:status csseditor
assert_fail    "module:delete refuses a module whose folder is gone"   $CLI module:delete csseditor
assert_output_contains "module:delete --force --dry-run reports the removal" "would be removed from the database"   $CLI module:delete csseditor --force --dry-run
assert_success "module:delete --force removes the registration"   $CLI module:delete csseditor --force
assert_fail    "the module is gone"   $CLI module:status csseditor

assert_success "module:download csseditor --install (again)"   $CLI module:download csseditor --install
run            "make CSSEditor require another Omeka S version"   sed -i 's/^omeka_version_constraint.*/omeka_version_constraint = "^99.0.0"/' /var/www/omeka-s/modules/CSSEditor/config/module.ini
assert_output_contains "module:status csseditor is 'invalid_omeka_version'" "invalid_omeka_version"   $CLI module:status csseditor
assert_fail    "module:delete refuses a registered module Omeka S can not uninstall"   $CLI module:delete csseditor
assert_success "the folder is kept"   test -d /var/www/omeka-s/modules/CSSEditor
assert_success "module:delete --force removes registration and folder"   $CLI module:delete csseditor --force
assert_success "the folder is gone"   test ! -d /var/www/omeka-s/modules/CSSEditor
assert_fail    "the registration is gone"   $CLI module:status csseditor

# ── themes ──────────────────────────────────────────────────────────────────

section "Themes"

# check theme:list returns json with zero themes
assert_output_is "theme:list with default theme" "1"   bash -c "$CLI theme:list --json | jq '. | length'"
assert_success "download and install freedom theme"    $CLI theme:download freedom
assert_output_is "theme:list with two themes" "2"   bash -c "$CLI theme:list --json | jq '. | length'"

# offline mode: no repository lookups, the installed themes are still listed
assert_output_is "theme:list --offline --json lists the same themes" "2" \
    bash -c "$CLI theme:list --offline --json | jq '. | length'"
assert_success "theme:list --offline --json has no version update info" \
    bash -c "$CLI theme:list --offline --json | jq -e 'all(.[]; .latestVersion == null and .updateAvailable == null)'"
assert_success "theme:list --offline matches online apart from the update info" \
    bash -c "diff <($CLI theme:list --json | jq -S 'map(del(.latestVersion, .updateAvailable))') <($CLI theme:list --offline --json | jq -S 'map(del(.latestVersion, .updateAvailable))')"
assert_success "OMEKA_S_CLI_OFFLINE=1 theme:list --json has no version update info" \
    bash -c "OMEKA_S_CLI_OFFLINE=1 $CLI theme:list --json | jq -e 'length == 2 and all(.[]; .latestVersion == null)'"
assert_success "theme:list --offline (table) prints no repository warning" \
    bash -c "! $CLI theme:list --offline 2>&1 | grep -qi 'unavailable'"
assert_fail    "theme:list --offline --outdated fails" $CLI theme:list --offline --outdated
assert_fail    "theme:search --offline fails" $CLI theme:search freedom --offline
assert_success "theme:download freedom --offline: already on disk, warns and exits 0" \
    bash -c "out=\$($CLI theme:download freedom --offline 2>&1) && echo \"\$out\" | grep -q 'already exists'"
assert_fail    "theme:download --offline of a theme not on disk exits non-zero" $CLI theme:download nonexistent-theme-xyz --offline

# theme:search against the repositories
assert_success "theme:search freedom finds it" \
    bash -c "set -o pipefail; $CLI theme:search freedom --json | jq -e 'any(.[]; (.id | ascii_downcase) == \"freedom\")'"
assert_success "theme:search without a query lists the themes" \
    bash -c "set -o pipefail; $CLI theme:search --json | jq -e 'length > 1'"
assert_success "theme:search with no match is an empty list" \
    bash -c "set -o pipefail; $CLI theme:search nonexistent-theme-xyz --json | jq -e 'length == 0'"
assert_output_contains "theme:search with no match says so" "No themes found"  $CLI theme:search nonexistent-theme-xyz
assert_success "theme:search --include-incompatible lists at least as many themes" \
    bash -c "set -o pipefail; all=\$($CLI theme:search --include-incompatible --json | jq length) && compatible=\$($CLI theme:search --json | jq length) && test \"\$all\" -ge \"\$compatible\""

assert_success "delete freedom theme"    $CLI theme:delete freedom
assert_success "download and install freedom theme again"    $CLI theme:download freedom
assert_fail    "install unknown theme fails"   $CLI theme:download nonexistent-theme-xyz --install

assert_fail    "theme:delete on an unknown theme fails"                      $CLI theme:delete ghosttheme
assert_success "theme:delete --ignore-not-found skips an unknown theme"      $CLI theme:delete ghosttheme --ignore-not-found
assert_output_is "the themes are untouched by the skip" "2"   bash -c "$CLI theme:list --json | jq '. | length'"

# theme:update; 1.0.6 is outdated on Omeka S 4.1 (latest compatible 1.0.7) and 4.2 (1.2.0), so the
# section passes with and without the Core section's update to 4.2
run              "clear theme backups of earlier runs"           bash -c "rm -rf ~/.omeka-s-cli/backups/themes/freedom"
assert_success   "install an older freedom"                      $CLI theme:download freedom:1.0.6 --force
# the bundled default theme can be outdated too (core:update leaves themes/ alone), so only freedom is checked
assert_output_contains "theme:update --all --dry-run lists freedom" "would be updated: .*freedom"  $CLI theme:update --all --dry-run
assert_output_is "--dry-run changed nothing" "1.0.6"             bash -c "$CLI theme:status freedom --json | jq -r '.[0].version'"
assert_success   "theme:update freedom --backup (from / with --base-path)"  bash -c "cd / && $CLI theme:update freedom --backup --base-path /var/www/omeka-s"
assert_output_is "freedom is up to date" "false"                 bash -c "$CLI theme:status freedom --json | jq -r '.[0].updateAvailable'"
assert_success   "the backup holds the old copy"                 bash -c "ls -d ~/.omeka-s-cli/backups/themes/freedom/*/config"
assert_success   "theme:update --all updates the other outdated themes"  $CLI theme:update --all
assert_output_contains "theme:update --all with nothing to do" "No themes to update."  $CLI theme:update --all
# an outdated theme that this Omeka S version rejects (e.g. after a core:update) is updated too
assert_success   "install an older freedom again"                $CLI theme:download freedom:1.0.6 --force
run              "make freedom require a future Omeka S"         bash -c "sed -i '/^omeka_version_constraint/d; /^\[info\]/a omeka_version_constraint = \"^99.0\"' /var/www/omeka-s/themes/freedom/config/theme.ini"
assert_output_is "freedom is invalid for this Omeka S" "invalid_omeka_version"  bash -c "$CLI theme:status freedom --json | jq -r '.[0].state'"
assert_output_contains "theme:update --all --dry-run lists the invalid theme" "would be updated: .*freedom"  $CLI theme:update --all --dry-run
assert_success   "theme:update --all updates it"                  $CLI theme:update --all
assert_success   "freedom is valid again"                         bash -c "$CLI theme:status freedom --json | jq -e '.[0].state != \"invalid_omeka_version\" and .[0].updateAvailable == false'"
assert_fail      "theme:update of an unknown theme fails"        $CLI theme:update ghosttheme
assert_success   "theme:update --ignore-not-found skips it"      $CLI theme:update ghosttheme --ignore-not-found
assert_fail      "theme:update --offline fails"                  $CLI theme:update freedom --offline
assert_fail      "theme:update with an id and --all fails"       $CLI theme:update freedom --all
# a git-installed theme keeps its folder (#62)
assert_success   "install Cozy from git"                         $CLI theme:download gh:omeka-s-themes/cozy#v1.6.3 --force
assert_output_contains "theme:update Cozy downloads it"         "Theme 'Cozy' .*downloaded"  $CLI theme:update Cozy
assert_success   "Cozy stays in themes/Cozy, no themes/cozy"     bash -c "test -d /var/www/omeka-s/themes/Cozy && ! test -e /var/www/omeka-s/themes/cozy"
run              "remove Cozy"                                   $CLI theme:delete Cozy --force

# ── users ────────────────────────────────────────────────────────────────────

section "Users"

assert_success "user:list returns results"                                                    $CLI user:list
assert_success "create test user"                                                             $CLI user:add test@example.com "Test User" reviewer test

assert_success "update test user name"                                                        $CLI user:update test@example.com --name "Updated User"
assert_output_contains "user:update --json shows updated name"            "Updated User"      bash -c "$CLI user:update test@example.com --name 'Updated User' --json"
assert_success "update test user role"                                                        $CLI user:update test@example.com --role editor
assert_fail    "update test user with invalid role fails"                                      $CLI user:update test@example.com --role invalid_role
assert_fail    "update test user with both --activate and --deactivate fails"                  $CLI user:update test@example.com --activate --deactivate
assert_fail    "update nonexistent user fails"                                                 $CLI user:update nonexistent@example.com --name "Foo"

assert_success "update test user password"                                                    $CLI user:update-password test@example.com "newpassword123"
assert_fail    "update password for nonexistent user fails"                                   $CLI user:update-password nonexistent@example.com "password"

assert_success "list API keys for test user (none yet)"                                       $CLI user:list-api-keys test@example.com
assert_success "create API key for test user"                                                 $CLI user:create-api-key test@example.com "test-key"
assert_success "list API keys for test user"                                                  $CLI user:list-api-keys test@example.com
assert_output_contains "user:list-api-keys --json shows key label"        "test-key"          bash -c "$CLI user:list-api-keys test@example.com --json"
assert_output_is "user:list-api-keys --json returns 1 key"                "1"                 bash -c "$CLI user:list-api-keys test@example.com --json | jq '. | length'"
assert_success "delete API key for test user"                                                 $CLI user:delete-api-key test@example.com "test-key"
assert_fail    "list API keys for nonexistent user fails"                                      $CLI user:list-api-keys nonexistent@example.com
assert_success "user:delete-api-key --ignore-not-found skips a missing user"                  $CLI user:delete-api-key nonexistent@example.com some-key --ignore-not-found
assert_success "user:delete-api-key --ignore-not-found skips a missing key"                   $CLI user:delete-api-key test@example.com no-such-key --ignore-not-found
assert_fail    "user:delete-api-key on a missing key still fails without the flag"            $CLI user:delete-api-key test@example.com no-such-key

assert_success "disable test user"                                                            $CLI user:disable test@example.com
assert_success "enable test user"                                                             $CLI user:enable test@example.com
assert_success "test user exists"                                                             $CLI user:exists test@example.com
assert_fail    "nonexistent user must not exist"                                               $CLI user:exists nonexistent@example.com
assert_success "delete test user"                                                             $CLI user:delete test@example.com
assert_fail    "delete nonexistent user fails"                                                 $CLI user:delete nonexistent@example.com

# --ignore-not-found: a migration script should skip a user that is absent, but never skip a
# mistake in the command itself

assert_fail    "user:update on a missing user fails without the flag"          $CLI user:update ghost@example.com --name "Ghost"
assert_success "user:update --ignore-not-found skips a missing user"           $CLI user:update ghost@example.com --name "Ghost" --ignore-not-found
assert_success "user:delete --ignore-not-found skips a missing user"           $CLI user:delete ghost@example.com --ignore-not-found
assert_success "user:enable --ignore-not-found skips a missing user"           $CLI user:enable ghost@example.com --ignore-not-found
assert_success "user:disable --ignore-not-found skips a missing user"          $CLI user:disable ghost@example.com --ignore-not-found
assert_success "user:update-password --ignore-not-found skips a missing user"  $CLI user:update-password ghost@example.com secret123 --ignore-not-found
assert_output_is "the skip prints no data with --json"  ""                     bash -c "$CLI user:update ghost@example.com --name 'Ghost' --ignore-not-found --json"
assert_output_contains "the skip warns on stderr" "Nothing to do"              bash -c "$CLI user:update ghost@example.com --name 'Ghost' --ignore-not-found --json 2>&1 >/dev/null"

assert_fail "--ignore-not-found still rejects --activate with --deactivate"    $CLI user:update ghost@example.com --activate --deactivate --ignore-not-found
assert_fail "--ignore-not-found still rejects an invalid role"                 $CLI user:update ghost@example.com --role bogus --ignore-not-found
assert_fail "--ignore-not-found still rejects an invalid email"                $CLI user:update ghost@example.com --email not-an-email --ignore-not-found

# the flag must not stop the commands working on a user that does exist
assert_success "create a user for the --ignore-not-found checks"               $CLI user:add ignore@example.com "Ignore Test" reviewer secret123
assert_success "user:update --ignore-not-found updates an existing user"       $CLI user:update ignore@example.com --role editor --ignore-not-found
assert_output_is "the role was really changed" "editor"                        bash -c "$CLI user:update ignore@example.com --ignore-not-found --json | jq -r .role"
assert_success "user:disable --ignore-not-found disables an existing user"     $CLI user:disable ignore@example.com --ignore-not-found
assert_output_is "the user is really inactive" "false"                         bash -c "$CLI user:update ignore@example.com --ignore-not-found --json | jq -r .is_active"
assert_success "user:enable --ignore-not-found enables an existing user"       $CLI user:enable ignore@example.com --ignore-not-found
assert_output_is "the user is really active" "true"                            bash -c "$CLI user:update ignore@example.com --ignore-not-found --json | jq -r .is_active"
assert_success "user:update-password --ignore-not-found on an existing user"   $CLI user:update-password ignore@example.com newsecret123 --ignore-not-found
assert_success "user:delete --ignore-not-found deletes an existing user"       $CLI user:delete ignore@example.com --ignore-not-found
assert_fail    "the user is really gone"                                       $CLI user:exists ignore@example.com

# ── sites ────────────────────────────────────────────────────────────────────

section "Sites"

run            "remove a site left by an earlier run"                          $CLI site:delete it-site --ignore-not-found
run            "remove a site left by an earlier run"                          $CLI site:delete 2024 --ignore-not-found
run            "remove a site left by an earlier run"                          $CLI site:delete it-owned --ignore-not-found
run            "remove a user left by an earlier run"                          $CLI user:delete site-editor@example.com --ignore-not-found

assert_success "site:list returns results"                                     $CLI site:list
assert_success "create a site"                                                 $CLI site:add "Integration Site" --slug it-site --summary "A test site"
assert_output_is "the site got the default theme" "default"                    bash -c "$CLI site:list --json | jq -r '.[] | select(.slug==\"it-site\") | .theme'"
assert_output_is "the site is public" "true"                                   bash -c "$CLI site:list --json | jq -r '.[] | select(.slug==\"it-site\") | .is_public'"
# Omeka only stores theme settings when the admin form is saved; the CLI stores the theme's ini defaults
SITE_CFG=/tmp/osc-site-cfg
# site_theme_setting <theme> <setting>: a theme setting of it-site
site_theme_setting() {
    rm -rf "$SITE_CFG"
    $CLI config:export "$SITE_CFG" --scope site_setting --quiet
    tail -n +2 "$SITE_CFG/core.site_setting.it-site.jsonc" | jq -r ".settings.theme_settings_$1.$2"
}
assert_output_is "site:add stored the theme's default settings" "#920b0b"      site_theme_setting default accent_color
assert_fail    "creating a site with an existing slug fails"                   $CLI site:add "Other Site" --slug it-site
assert_success "site:add --ignore-existing skips an existing slug"             $CLI site:add "Other Site" --slug it-site --ignore-existing
assert_fail    "site:add rejects an invalid slug"                              $CLI site:add "Bad Site" --slug "bad slug"
assert_fail    "site:add rejects a theme that is not installed"                $CLI site:add "Bad Site" --slug it-bad --theme no-such-theme

assert_success "update the site title"                                         $CLI site:update it-site --title "Renamed Site"
assert_output_contains "site:update --json shows the new title" "Renamed Site" bash -c "$CLI site:update it-site --title 'Renamed Site' --json"
# a partial update keeps the pages Omeka created with the site (a full update would delete them)
assert_output_is "the update kept the site's welcome page" "1"                 bash -c "curl -s 'http://localhost/api/sites?slug=it-site' | jq '.[0][\"o:page\"] | length'"
run            "change a theme setting of the site"                            bash -c "printf '%s' '{\"type\": \"site_setting\", \"module\": \"core\", \"site\": \"it-site\", \"settings\": {\"theme_settings_default\": {\"accent_color\": \"#000000\"}}}' > $SITE_CFG.json && $CLI config:import $SITE_CFG.json"
assert_success "a theme in other casing is accepted"                           $CLI site:update it-site --theme Default
assert_output_is "the theme is stored as its real id" "default"                bash -c "$CLI site:list --json | jq -r '.[] | select(.slug==\"it-site\") | .theme'"
assert_output_is "site:update --theme kept the changed theme setting" "#000000" site_theme_setting default accent_color
# another theme gets its own defaults, and the settings of the previous theme are kept
run            "the theme switch needs the freedom theme"                      $CLI theme:download freedom
assert_success "switch the site to another theme"                              $CLI site:update it-site --theme freedom
assert_output_is "site:update --theme stored the new theme's defaults" "#cb4b06" site_theme_setting freedom primary_color
assert_output_is "the previous theme's settings are kept" "#000000"            site_theme_setting default accent_color
assert_success "switch the site back to the default theme"                     $CLI site:update it-site --theme default
run            "clean up the site settings export"                             rm -rf "$SITE_CFG" "$SITE_CFG.json"
assert_success "make the site private"                                         $CLI site:update it-site --private
assert_output_is "the site is private" "false"                                 bash -c "$CLI site:list --json | jq -r '.[] | select(.slug==\"it-site\") | .is_public'"
assert_fail    "site:update rejects --public with --private"                   $CLI site:update it-site --public --private
assert_fail    "site:update rejects an invalid slug"                           $CLI site:update it-site --slug "bad slug"
assert_success "make it the default site"                                      $CLI site:update it-site --default
assert_output_is "the site is the default" "true"                              bash -c "$CLI site:list --json | jq -r '.[] | select(.slug==\"it-site\") | .is_default'"
assert_fail    "update a nonexistent site fails"                               $CLI site:update no-such-site --title "Foo"

# a numeric slug still finds its site (tried as an id first, then as a slug)
assert_success "create a site with a numeric slug"                             $CLI site:add "Year Site" --slug 2024
assert_success "site:update finds a site by its numeric slug"                  $CLI site:update 2024 --title "Year Site Renamed"
assert_output_is "the numeric-slug site was updated" "Year Site Renamed"       bash -c "$CLI site:list --json | jq -r '.[] | select(.slug==\"2024\") | .title'"
assert_success "delete the numeric-slug site"                                  $CLI site:delete 2024

# a numeric slug equal to another site's id is ambiguous: refuse, rather than act on the wrong site
IT_SITE_ID=""
if [[ $SECTION_SKIP -eq 0 ]]; then
    IT_SITE_ID=$($CLI site:list --json | jq -r '.[] | select(.slug=="it-site") | .id')
fi
run            "remove a site left by an earlier run"                          bash -c "$CLI site:list --json | jq -r '.[] | select(.title==\"Colliding Site\") | .id' | xargs -r -n1 $CLI site:delete"
assert_success "create a site whose slug is another site's id"                 $CLI site:add "Colliding Site" --slug "$IT_SITE_ID"
assert_fail    "site:update refuses an id that is also another site's slug"    $CLI site:update "$IT_SITE_ID" --title "Wrong Site"
assert_output_is "the site with that id was not touched" "Renamed Site"        bash -c "$CLI site:list --json | jq -r '.[] | select(.slug==\"it-site\") | .title'"
run            "delete the colliding site"                                     bash -c "$CLI site:list --json | jq -r '.[] | select(.title==\"Colliding Site\") | .id' | xargs -r -n1 $CLI site:delete"

# permissions: o:site_permission replaces the whole list, so changing one must keep the others
assert_success "create a user for the permission checks"                       $CLI user:add site-editor@example.com "Site Editor" editor secret123
assert_success "site:list-permissions lists the creating admin"                $CLI site:list-permissions it-site
assert_success "grant the user a site role"                                    $CLI site:set-permission it-site site-editor@example.com editor
assert_output_is "the permission is listed" "editor"                           bash -c "$CLI site:list-permissions it-site --json | jq -r '.[] | select(.email==\"site-editor@example.com\") | .role'"
assert_output_contains "granting the same role again only warns" "already"     $CLI site:set-permission it-site site-editor@example.com editor
assert_success "change the user's site role"                                   $CLI site:set-permission it-site site-editor@example.com admin
assert_output_is "the role was really changed" "admin"                         bash -c "$CLI site:list-permissions it-site --json | jq -r '.[] | select(.email==\"site-editor@example.com\") | .role'"
assert_output_is "the creating admin kept its permission" "2"                  bash -c "$CLI site:list-permissions it-site --json | jq 'length'"
assert_fail    "site:set-permission rejects an invalid role"                   $CLI site:set-permission it-site site-editor@example.com owner
assert_fail    "site:set-permission on a missing user fails"                   $CLI site:set-permission it-site ghost@example.com viewer
assert_fail    "site:set-permission on a missing site fails"                   $CLI site:set-permission ghost-site site-editor@example.com viewer
assert_success "delete the user's permission"                                  $CLI site:delete-permission it-site site-editor@example.com
assert_output_is "only the creating admin is left" "1"                         bash -c "$CLI site:list-permissions it-site --json | jq 'length'"
assert_fail    "deleting a permission that is gone fails"                      $CLI site:delete-permission it-site site-editor@example.com
assert_success "site:delete-permission --ignore-not-found skips a missing permission" $CLI site:delete-permission it-site site-editor@example.com --ignore-not-found
assert_success "site:delete-permission --ignore-not-found skips a missing site"       $CLI site:delete-permission ghost-site site-editor@example.com --ignore-not-found

# --owner: the owner becomes the only site admin (instead of the elevated global admin)
assert_success "create a site with an explicit owner"                          $CLI site:add "Owned Site" --slug it-owned --owner site-editor@example.com
assert_output_is "the owner is set" "site-editor@example.com"                  bash -c "$CLI site:list --json | jq -r '.[] | select(.slug==\"it-owned\") | .owner'"
assert_output_is "the owner is the only permission" "site-editor@example.com:admin" bash -c "$CLI site:list-permissions it-owned --json | jq -r '.[] | \"\\(.email):\\(.role)\"'"
assert_success "delete the owned site"                                         $CLI site:delete it-owned
run            "remove the permission test user"                               $CLI user:delete site-editor@example.com

# --ignore-not-found: skip a missing site, but never a mistake in the command itself
assert_success "site:update --ignore-not-found skips a missing site"           $CLI site:update ghost-site --title "Ghost" --ignore-not-found
assert_output_is "the skip prints no data with --json" ""                      bash -c "$CLI site:update ghost-site --title Ghost --ignore-not-found --json"
assert_output_contains "the skip warns on stderr" "Nothing to do"              bash -c "$CLI site:update ghost-site --title Ghost --ignore-not-found --json 2>&1 >/dev/null"
assert_fail    "--ignore-not-found still rejects an invalid slug"              $CLI site:update ghost-site --slug "bad slug" --ignore-not-found
assert_success "site:delete --ignore-not-found skips a missing site"           $CLI site:delete ghost-site --ignore-not-found

assert_success "delete the site"                                               $CLI site:delete it-site
assert_output_is "the site is really gone" ""                                  bash -c "$CLI site:list --json | jq -r '.[] | select(.slug==\"it-site\") | .slug'"
assert_fail    "deleting the default site cleared default_site"                $CLI config:get default_site
assert_fail    "delete a nonexistent site fails"                               $CLI site:delete it-site

# ── vocabularies ─────────────────────────────────────────────────────────────

section "Vocabularies"
assert_success "vocabulary:list returns results" $CLI vocabulary:list
assert_success "add vocabulary schema.org using --source option" $CLI vocabulary:import --source "https://schema.org/version/latest/schemaorg-current-https.rdf" --namespace-uri="https://schema.org/" --prefix="schema" --label="schema.org"
assert_success "delete vocabulary schema.org" $CLI vocabulary:delete schema
assert_success "deprecated --url option still imports" $CLI vocabulary:import --url "https://schema.org/version/latest/schemaorg-current-https.rdf" --namespace-uri="https://schema.org/" --prefix="schema" --label="schema.org"
assert_success "delete vocabulary schema.org" $CLI vocabulary:delete schema
assert_success "add vocabulary schema.org from local config (source url)" $CLI vocabulary:import --config /app/omeka-s-cli/examples/vocabulary/schema-dot-org.json
assert_success "delete vocabulary schema.org" $CLI vocabulary:delete schema
assert_success "add vocabulary from local config with a RELATIVE source" $CLI vocabulary:import --config /app/omeka-s-cli/examples/vocabulary/example-local.json
assert_success "delete the relative-source vocabulary" $CLI vocabulary:delete ex

# vocabulary:create-import-config writes the config that vocabulary:import --config reads
VOCAB_CFG=/tmp/osc-vocab-config
run "remove a vocabulary left by an earlier run" $CLI vocabulary:delete ex --ignore-not-found
run "make a directory with a local vocabulary" bash -c "rm -rf $VOCAB_CFG && mkdir -p $VOCAB_CFG && cp /app/omeka-s-cli/examples/vocabulary/example.ttl $VOCAB_CFG/"
assert_success "vocabulary:create-import-config prints the config" \
    bash -c "set -o pipefail; $CLI vocabulary:create-import-config --source example.ttl --namespace-uri 'http://example.org/ns#' --prefix ex --label Example --format turtle | jq -e '.source == \"example.ttl\" and .namespaceUri == \"http://example.org/ns#\" and .prefix == \"ex\" and .label == \"Example\" and .format == \"turtle\"'"
# printed, the config is clean JSON also for a source outside the working directory (no warning on stdout)
assert_success "vocabulary:create-import-config prints clean JSON for a source elsewhere" \
    bash -c "set -o pipefail; cd /tmp && $CLI vocabulary:create-import-config --source /usr/share/x.ttl --namespace-uri 'http://example.org/ns#' --prefix ex --label Example | jq -e '.source == \"../usr/share/x.ttl\"'"
# a typed --source is relative to the working directory; the config gets it relative to itself
assert_success "vocabulary:create-import-config --output writes the file" \
    $CLI vocabulary:create-import-config --source $VOCAB_CFG/example.ttl --namespace-uri 'http://example.org/ns#' --prefix ex --label Example --format turtle --output $VOCAB_CFG/ex.json
assert_success "the written config has the same fields" jq -e '.source == "example.ttl" and .prefix == "ex" and .format == "turtle"' $VOCAB_CFG/ex.json
assert_success "vocabulary:import --config imports the created config" $CLI vocabulary:import --config $VOCAB_CFG/ex.json
assert_success "delete the vocabulary of the created config" $CLI vocabulary:delete ex
assert_fail "vocabulary:create-import-config without --prefix fails" \
    $CLI vocabulary:create-import-config --source example.ttl --namespace-uri 'http://example.org/ns#' --label Example
assert_fail "vocabulary:create-import-config with an unknown --format fails" \
    $CLI vocabulary:create-import-config --source example.ttl --namespace-uri 'http://example.org/ns#' --prefix ex --label Example --format bogus
run "remove the config directory" rm -rf $VOCAB_CFG

# a config file's source follows the file rules: relative to the config, inside its folder unless --root
VOCAB_ROOT=/tmp/osc-vocab-root
if [[ $SECTION_SKIP -eq 0 ]]; then
    rm -rf $VOCAB_ROOT && mkdir -p $VOCAB_ROOT/cfg $VOCAB_ROOT/rdf
    cp /app/omeka-s-cli/examples/vocabulary/example.ttl $VOCAB_ROOT/rdf/
    echo '{"source": "../rdf/example.ttl", "label": "Example", "namespaceUri": "http://example.org/ns#", "prefix": "ex", "format": "turtle"}' > $VOCAB_ROOT/cfg/up.json
    echo "{\"source\": \"$VOCAB_ROOT/rdf/example.ttl\", \"label\": \"Example\", \"namespaceUri\": \"http://example.org/ns#\", \"prefix\": \"ex\", \"format\": \"turtle\"}" > $VOCAB_ROOT/cfg/abs.json
fi
assert_output_contains "vocabulary:import --config refuses an absolute source" "absolute path" \
    $CLI vocabulary:import --config $VOCAB_ROOT/cfg/abs.json
assert_output_contains "vocabulary:import --config refuses a source outside its folder" "outside the root" \
    $CLI vocabulary:import --config $VOCAB_ROOT/cfg/up.json
assert_success "vocabulary:import --config --root widens it" $CLI vocabulary:import --config $VOCAB_ROOT/cfg/up.json --root $VOCAB_ROOT
run "delete the vocabulary of the widened config" $CLI vocabulary:delete ex
run "remove the root config directory" rm -rf $VOCAB_ROOT
assert_success "add vocabulary person-name-vocabulary from remote config" $CLI vocabulary:import --config https://raw.githubusercontent.com/GhentCDH/Omeka-S-Vocabularies/refs/heads/main/person-name-vocabulary.json

run "delete vocabulary person-name-vocabulary" $CLI vocabulary:delete pvn

# import a vocabulary from a repository (LOV)
assert_success "vocabulary:search returns results"                            bash -c "$CLI vocabulary:search event --repository lov --json | jq -e '. | length > 0'"
assert_output_contains "vocabulary:search finds a known vocabulary" "lov:foaf"   $CLI vocabulary:search foaf --repository lov
assert_fail    "vocabulary:import-from-repo with an unknown identifier fails"   $CLI vocabulary:import-from-repo lov:nonexistent-vocab-xyz
assert_success "vocabulary:import-from-repo lov:event"                         $CLI vocabulary:import-from-repo lov:event
assert_success "the repository-imported vocabulary can be deleted"             $CLI vocabulary:delete event

assert_fail    "vocabulary:delete on an unknown prefix fails"                 $CLI vocabulary:delete ghostvocab
assert_success "vocabulary:delete --ignore-not-found skips an unknown prefix" $CLI vocabulary:delete ghostvocab --ignore-not-found

# ── custom vocabularies ──────────────────────────────────────────────────────

section "Custom vocabularies"

run "ensure customvocab module is not installed" $CLI module:delete customvocab --force

assert_fail "custom-vocabulary:list with missing customvocab module" $CLI custom-vocabulary:list
assert_success "module:download customvocab --install"             $CLI module:download customvocab --install
assert_output_is "custom-vocabulary:list returns 0 results" "0"        bash -c "$CLI custom-vocabulary:list --json | jq '. | length'"
assert_success "custom-vocabulary:import custom_vocab_terms.json"         $CLI custom-vocabulary:import /app/omeka-s-cli/examples/custom-vocabulary/custom_vocab_terms.json --update
assert_success "custom-vocabulary:import custom_vocab_uris.json"         $CLI custom-vocabulary:import /app/omeka-s-cli/examples/custom-vocabulary/custom_vocab_uris.json --update
assert_output_is "custom-vocabulary:list returns 2 results" "2"        bash -c "$CLI custom-vocabulary:list --json | jq '. | length'"
assert_success "custom-vocabulary:list custom_vocab_terms"         $CLI custom-vocabulary:delete custom-vocab-terms
assert_success "custom-vocabulary:list custom_vocab_uris"         $CLI custom-vocabulary:delete custom-vocab-uris
assert_success "custom-vocabulary:list returns 0 results after deletion"         $CLI custom-vocabulary:list

# item set based vocabularies reference their item set by a property value (unique per run, item sets are not cleaned up)
CV_URN="urn:middle-earth:item-set:palantiri-$$-$RANDOM"
if [[ $SECTION_SKIP -eq 0 ]]; then
    mkdir -p /tmp/cv-files
    printf '{ "dcterms:title": [ { "generator": "literal", "mode": "values", "values": [ "The Seeing-stones of Arnor and Gondor" ] } ],
  "dcterms:identifier": [ { "generator": "literal", "mode": "values", "values": [ "%s" ] } ] }' "$CV_URN" \
        > /tmp/cv-files/item-set.json
    jq --arg urn "$CV_URN" '."o:item_set"."o-ref:ref"."dcterms:identifier" = $urn' \
        /app/omeka-s-cli/examples/custom-vocabulary/custom_vocab_item_set.json > /tmp/cv-files/item-set-vocab.json
    rm -f /tmp/cv-files/export.json /tmp/cv-files/terms-export.json
fi
assert_fail    "custom-vocabulary:import fails when the item set does not exist"   $CLI custom-vocabulary:import /tmp/cv-files/item-set-vocab.json
assert_success "dummy:create-item-sets creates the referenced item set"          $CLI dummy:create-item-sets -n 1 --config /tmp/cv-files/item-set.json
assert_success "custom-vocabulary:import an item set vocabulary"                 $CLI custom-vocabulary:import /tmp/cv-files/item-set-vocab.json
assert_output_is "the imported vocabulary has type resource" "resource"          bash -c "$CLI custom-vocabulary:list --json | jq -r '.[] | select(.label == \"Palantíri\") | .type'"
assert_success "custom-vocabulary:export an item set vocabulary to a file"       $CLI custom-vocabulary:export Palantíri /tmp/cv-files/export.json
assert_success "custom-vocabulary:export prints what it writes to a file"        bash -c "diff <($CLI custom-vocabulary:export Palantíri) /tmp/cv-files/export.json"
assert_output_is "the export identifies the item set by dcterms:identifier" "$CV_URN"   jq -r '."o:item_set"."o-ref:ref"."dcterms:identifier"' /tmp/cv-files/export.json
assert_fail    "custom-vocabulary:export fails when the item set has no value for --item-set-property" \
    $CLI custom-vocabulary:export Palantíri --item-set-property dcterms:subject
if [[ $SECTION_SKIP -eq 0 ]]; then
    jq '."o:item_set" = {"property": "dcterms:identifier", "value": ."o:item_set"."o-ref:ref"."dcterms:identifier"}' \
        /tmp/cv-files/export.json > /tmp/cv-files/old-format.json
fi
assert_fail    "custom-vocabulary:import rejects the old {property, value} item set format" \
    $CLI custom-vocabulary:import /tmp/cv-files/old-format.json --label "Palantíri (old)"
assert_success "custom-vocabulary:delete the item set vocabulary"                $CLI custom-vocabulary:delete Palantíri
assert_success "custom-vocabulary:import the exported file (round trip)"         $CLI custom-vocabulary:import /tmp/cv-files/export.json
assert_success "dummy:create-item-sets creates a second item set with the same identifier" \
    $CLI dummy:create-item-sets -n 1 --config /tmp/cv-files/item-set.json
assert_output_contains "custom-vocabulary:import fails on an ambiguous item set" "Several item sets" \
    $CLI custom-vocabulary:import /tmp/cv-files/item-set-vocab.json --update
assert_success "custom-vocabulary:delete the round-tripped vocabulary"           $CLI custom-vocabulary:delete Palantíri

# a URI identifier with a label is referenced by its URI, not its label
CV_URI="https://example.org/sets/seeing-stones-$$-$RANDOM"
if [[ $SECTION_SKIP -eq 0 ]]; then
    jq -n --arg uri "$CV_URI" '{
        "@context": {"dcterms": "http://purl.org/dc/terms/", "o": "http://omeka.org/s/vocabs/o#"},
        "dcterms:title": [{"type": "literal", "@value": ("Seeing-stones " + $uri)}],
        "dcterms:identifier": [{"type": "uri", "@id": $uri, "o:label": "Seeing-stones"}]
    }' > /tmp/cv-files/uri-item-set.jsonld
    jq --arg uri "$CV_URI" '."o:item_set"."o-ref:ref"."dcterms:identifier" = $uri | ."o:label" = "Palantíri (URI)"' \
        /app/omeka-s-cli/examples/custom-vocabulary/custom_vocab_item_set.json > /tmp/cv-files/uri-vocab.json
fi
assert_success "item-set:import an item set with a URI identifier"              $CLI item-set:import /tmp/cv-files/uri-item-set.jsonld
assert_success "custom-vocabulary:import a vocabulary referencing it by URI"     $CLI custom-vocabulary:import /tmp/cv-files/uri-vocab.json
assert_output_is "the export references the item set by its URI, not its label" "$CV_URI" \
    bash -c "$CLI custom-vocabulary:export 'Palantíri (URI)' | jq -r '.\"o:item_set\".\"o-ref:ref\".\"dcterms:identifier\"'"
assert_success "custom-vocabulary:delete the URI vocabulary"                     $CLI custom-vocabulary:delete "Palantíri (URI)"

# a terms vocabulary exports to a valid json file
assert_success "custom-vocabulary:import custom_vocab_terms.json"                $CLI custom-vocabulary:import /app/omeka-s-cli/examples/custom-vocabulary/custom_vocab_terms.json
assert_success "custom-vocabulary:export a terms vocabulary to a file"           $CLI custom-vocabulary:export custom-vocab-terms /tmp/cv-files/terms-export.json
assert_output_is "the exported file contains the terms" "3"                      jq '."o:terms" | length' /tmp/cv-files/terms-export.json
assert_success "custom-vocabulary:delete custom_vocab_terms"                     $CLI custom-vocabulary:delete custom-vocab-terms

assert_fail    "custom-vocabulary:delete on an unknown vocabulary fails"                 $CLI custom-vocabulary:delete ghostcv
assert_success "custom-vocabulary:delete --ignore-not-found skips an unknown vocabulary" $CLI custom-vocabulary:delete ghostcv --ignore-not-found

# ── resource templates ───────────────────────────────────────────────────────

section "Resource templates"
assert_success "resource-template:list returns results"         $CLI resource-template:list
assert_success "delete base resource template"                  $CLI resource-template:delete "base resource"
assert_fail 'delete nonexistent resource template fails'        $CLI resource-template:delete "nonexistent resource template"
assert_success 'resource-template:delete --ignore-not-found skips a missing template'  $CLI resource-template:delete "nonexistent resource template" --ignore-not-found
assert_fail    "import nonexistent file fails"                  $CLI resource-template:import /tmp/nonexistent.json

# the Modules section installs these; make sure they are there when this section runs on its own
run "make sure Common is installed" $CLI module:download common --install
run "make sure Log is installed"    $CLI module:download log --install

run "ensure dependencies for template with dependencies are not installed" $CLI module:disable log
run "ensure dependencies for template with dependencies are not installed" $CLI module:disable common

assert_fail "import base resource template (common module disabled)"                  $CLI resource-template:import /app/omeka-s-cli/examples/resource-template/base_resource.json

run "ensure dependencies are installed installed" $CLI module:enable common
run "ensure dependencies are installed installed" $CLI module:enable log

assert_success "import base resource template (common module enabled)"                  $CLI resource-template:import /app/omeka-s-cli/examples/resource-template/base_resource.json

run    "module:delete numericdatatypes"   $CLI module:delete numericdatatypes --force
run    "module:delete valuesuggest --force (uninstall first)"   $CLI module:delete valuesuggest --force
run    "module:delete NdeTermennetwerk --force (uninstall first)"   $CLI module:delete NdeTermennetwerk --force

assert_fail "import resource template with missing dependencies"    $CLI resource-template:import /app/omeka-s-cli/examples/resource-template/template-with-dependencies.json --update
assert_success "install dependency: vocabulary schema.org from local config" $CLI vocabulary:import --config /app/omeka-s-cli/examples/vocabulary/schema-dot-org.json
assert_success "install dependency: numericdatatypes" $CLI module:download numericdatatypes --install --force
assert_success "install dependency: valuesuggest" $CLI module:download valuesuggest --install --force
assert_success "install dependency: NdeTermennetwerk"    $CLI module:download NdeTermennetwerk --install --force
assert_success "re-import resource template with dependencies"    $CLI resource-template:import /app/omeka-s-cli/examples/resource-template/template-with-dependencies.json --update

# resource-template:export, by label and by id, and the export imports again
RT_EXPORT=/tmp/osc-rt-export
run "clear the export directory"                                    bash -c "rm -rf $RT_EXPORT && mkdir -p $RT_EXPORT"
assert_success "resource-template:export by label prints the template" \
    bash -c "set -o pipefail; $CLI resource-template:export Letters | jq -e '.\"o:label\" == \"Letters\"'"
RT_ID=""
if [[ $SECTION_SKIP -eq 0 ]]; then RT_ID=$($CLI resource-template:list --json 2>/dev/null | jq '.[] | select(.label == "Letters") | .id'); fi
assert_success "resource-template:export by id writes a file"       $CLI resource-template:export "$RT_ID" $RT_EXPORT/letters.json
assert_success "the file holds the template and its properties" \
    jq -e '."o:label" == "Letters" and (."o:resource_template_property" | length) > 0' $RT_EXPORT/letters.json
assert_success "the exported template imports again"                $CLI resource-template:import $RT_EXPORT/letters.json --update
assert_fail    "resource-template:export of an unknown template fails"  $CLI resource-template:export "nonexistent resource template"
run "remove the export directory"                                   rm -rf $RT_EXPORT

# todo: add test for resource-template with customvocab dependency

# ── items ────────────────────────────────────────────────────────

section "Items"
ITEMS=/app/omeka-s-cli/examples/items
# first imports accept "created" or "exists", so the section also passes on an instance a previous run filled
assert_success "item-set:import an item set"                     bash -c "$CLI item-set:import $ITEMS/item-set-paintings.jsonld --json | jq -e '.status == \"created\" or .status == \"exists\"'"
assert_output_contains "item-set:import again skips it"          "already exists"   $CLI item-set:import $ITEMS/item-set-paintings.jsonld
assert_success "item:import with a local upload and an html media" bash -c "$CLI item:import $ITEMS/item-mona-lisa.jsonld -m upload=$ITEMS/media/pixel.png -m 'html=<p>Note</p>' --json | jq -e '.status == \"created\" or .status == \"exists\"'"
assert_success "the item has its 2 media, its item set and its class" bash -c "$CLI item:list -p dcterms:identifier=item-mona-lisa --json | jq -e '.[0].media == 2 and .[0].itemSets == 1 and .[0].class == \"dctype:StillImage\"'"
assert_success "item:import a link to an item imported earlier" bash -c "$CLI item:import $ITEMS/item-linked.jsonld --json | jq -e '.status == \"created\" or .status == \"exists\"'"
assert_success "item:export keeps warnings out of the JSON on stdout" bash -c "$CLI item:export \$($CLI item:list -p dcterms:identifier=item-linked --json | jq '.[0].id') --reference-by dcterms:alternative 2>/dev/null | jq -e '.\"o:title\"'"
assert_success "item:export writes the link as an o-ref:ref"    bash -c "$CLI item:export \$($CLI item:list -p dcterms:identifier=item-linked --json | jq '.[0].id') --reference-by dcterms:identifier | jq -e '.\"dcterms:relation\"[0].\"o-ref:ref\".\"dcterms:identifier\" == \"item-mona-lisa\"'"
run    "item:import an item without o-ref:id"                    $CLI item:import $ITEMS/item-no-id.jsonld
assert_output_contains "item:import again skips it by title"     "already exists"   $CLI item:import $ITEMS/item-no-id.jsonld
assert_output_contains "a missing vocabulary is a clean error"   "which is not installed (vocabulary:import)"   $CLI item:import $ITEMS/item-missing-vocab.jsonld
assert_fail    "a missing vocabulary fails the import"           $CLI item:import $ITEMS/item-missing-vocab.jsonld
assert_output_contains "an unknown data type is a clean error"   'data type "unknown:thing" is not available'   $CLI item:import $ITEMS/item-bad-datatype.jsonld
assert_output_contains "an unresolved link is a clean error"   'to items with dcterms:identifier = "item-missing" not found'   $CLI item:import $ITEMS/item-broken-ref.jsonld
assert_fail    "an unresolved link fails the import"             $CLI item:import $ITEMS/item-broken-ref.jsonld
assert_success "an unresolved link creates no item"              bash -c "set -o pipefail; $CLI item:list -p dcterms:identifier=item-broken-ref --json | jq -e 'length == 0'"
assert_success "item:import a raw Omeka export"                  bash -c "$CLI item:import $ITEMS/item-raw.jsonld --json | jq -e '.status == \"created\" or .status == \"exists\"'"
ITEM_COUNT=$($CLI item:list --limit 1000 --json 2>/dev/null | jq 'length')
assert_fail    "a rejected media file fails the import"          $CLI item:import $ITEMS/item-rejected-media.jsonld -m upload=$ITEMS/media/not-allowed.sh
assert_output_is "a rejected media file leaves no item behind"   "$ITEM_COUNT"   bash -c "$CLI item:list --limit 1000 --json | jq 'length'"
ORIGINALS=$( (ls /var/www/omeka-s/files/original 2>/dev/null || true) | wc -l)
assert_fail    "a rejected file among valid ones fails the import" $CLI item:import $ITEMS/item-rejected-media.jsonld -m upload=$ITEMS/media/pixel.png -m upload=$ITEMS/media/not-allowed.sh
assert_output_is "a failed import stores no file"                "$ORIGINALS"   bash -c "ls /var/www/omeka-s/files/original 2>/dev/null | wc -l"
run    "clear the export directory"                              rm -rf /tmp/osc-items-export
assert_success "item:export --output-dir writes one file per item" bash -c "$CLI item:export -p dcterms:identifier=item-mona-lisa --output-dir /tmp/osc-items-export --reference-by dcterms:identifier && test \$(ls /tmp/osc-items-export | wc -l) -eq 1"
assert_output_contains "re-importing the export skips the item" "already exists"   bash -c "$CLI item:import /tmp/osc-items-export/*.jsonld"
assert_output_contains "item:export of several items needs --output-dir" "use --output-dir"   $CLI item:export
run    "make a read-only directory"  bash -c "rm -rf /tmp/osc-readonly && mkdir /tmp/osc-readonly && chmod 0555 /tmp/osc-readonly"
assert_fail            "item:export to an unwritable file fails"       $CLI item:export -p dcterms:identifier=item-mona-lisa --output /tmp/osc-readonly/item.jsonld
assert_output_contains "item:export names the reason" "Permission denied"  $CLI item:export -p dcterms:identifier=item-mona-lisa --output /tmp/osc-readonly/item.jsonld
assert_fail            "a failed item:export prints no success line" \
    bash -c "$CLI item:export -p dcterms:identifier=item-mona-lisa --output /tmp/osc-readonly/item.jsonld 2>&1 | grep -q 'exported to'"
assert_fail            "item:export --output-dir into an unwritable directory fails"  $CLI item:export -p dcterms:identifier=item-mona-lisa --output-dir /tmp/osc-readonly/sub
assert_success "item:search finds the item"                      bash -c "$CLI item:search 'Mona' --json | jq -e 'any(.[]; .title == \"Mona Lisa\")'"
assert_output_contains "item:list --class with an unknown class" "Unknown resource class"   $CLI item:list --class dctype:Foo
assert_success "item-set:list lists the item set"                bash -c "$CLI item-set:list --json | jq -e 'any(.[]; .title == \"Paintings\")'"
assert_success "item-set:search finds the item set"              bash -c "set -o pipefail; $CLI item-set:search Paintings --json | jq -e 'any(.[]; .title == \"Paintings\")'"
assert_success "item-set:search with no match is an empty list"  bash -c "set -o pipefail; $CLI item-set:search nonexistent-xyz --json | jq -e 'length == 0'"
SET_ID=""
if [[ $SECTION_SKIP -eq 0 ]]; then SET_ID=$($CLI item-set:list -p dcterms:identifier=item-set-paintings --json 2>/dev/null | jq '.[0].id'); fi
assert_success "item-set:export prints the item set"             bash -c "set -o pipefail; $CLI item-set:export $SET_ID | jq -e '.\"o:title\" == \"Paintings\"'"
run    "clear the item set export directory"                     rm -rf /tmp/osc-item-sets-export
assert_success "item-set:export --output-dir writes one file per item set" \
    bash -c "$CLI item-set:export -p dcterms:identifier=item-set-paintings --output-dir /tmp/osc-item-sets-export --reference-by dcterms:identifier && test \$(ls /tmp/osc-item-sets-export | wc -l) -eq 1 && ls /tmp/osc-item-sets-export/*-paintings.jsonld"
assert_output_contains "re-importing the exported item set skips it" "already exists"   bash -c "$CLI item-set:import /tmp/osc-item-sets-export/*.jsonld"
assert_fail    "item-set:export with --output and --output-dir fails" $CLI item-set:export $SET_ID --output /tmp/osc-item-sets-export/x.jsonld --output-dir /tmp/osc-item-sets-export
run    "remove the item set export directory"                    rm -rf /tmp/osc-item-sets-export
assert_success "media:ingesters lists upload"                    bash -c "$CLI media:ingesters --json | jq -e 'any(.[]; .name == \"upload\")'"
assert_success "media:add adds an html media"                    bash -c "$CLI media:add \$($CLI item:list -p dcterms:identifier=item-linked --json | jq '.[0].id') --ingester html --source '<p>Note</p>' --json | jq -e '.ingester == \"html\"'"
assert_fail    "media:add to a missing item fails"               $CLI media:add 999999 --ingester html --source '<p>x</p>'
# media options: any key reaches the ingester; title and properties in the simple notation
SQL="mysql --raw -u root -proot -h db -N omeka"
MEDIA_TITLE_SQL="select group_concat(v.value) from value v join property p on p.id = v.property_id join vocabulary vo on vo.id = p.vocabulary_id where vo.prefix = 'dcterms' and p.local_name = 'title' and v.resource_id ="
YT_ID=""; OPT_ITEM=""
if [[ $SECTION_SKIP -eq 0 ]]; then
    YT_ID=$($CLI media:add $($CLI item:list -p dcterms:identifier=item-linked --json 2>/dev/null | jq '.[0].id') \
        --data '{"ingester": "youtube", "source": "https://www.youtube.com/watch?v=dQw4w9WgXcQ", "start": "30", "title": "Clip"}' --json 2>/dev/null | jq '.id')
    rm -rf /tmp/osc-media-file && mkdir -p /tmp/osc-media-file && cp $ITEMS/media/pixel.png /tmp/osc-media-file/
    echo '{"ingester": "upload", "source": "pixel.png", "title": "From a file", "dcterms:description": "Relative to the JSON file"}' > /tmp/osc-media-file/media.json
fi
assert_success "media:add --data passes start to the youtube ingester" bash -c "echo 'select data from media where id = $YT_ID' | $SQL | jq -e '.start == \"30\"'"
assert_output_is "media:add --data sets the media title" "Clip"  bash -c "echo \"$MEDIA_TITLE_SQL $YT_ID\" | $SQL"
# jq 1.6 -e exits 0 on empty input: pipefail makes a failing CLI fail the check
OBJ2_ID=""
if [[ $SECTION_SKIP -eq 0 ]]; then OBJ2_ID=$($CLI item:list -p dcterms:identifier=item-linked --json 2>/dev/null | jq '.[0].id'); fi
assert_success "media:add --json-file resolves an upload relative to the file" bash -c "set -o pipefail; cd / && $CLI media:add $OBJ2_ID --base-path /var/www/omeka-s --json-file /tmp/osc-media-file/media.json --json | jq -e '.ingester == \"upload\"'"
if [[ $SECTION_SKIP -eq 0 ]]; then
    rm -rf /tmp/osc-media-flag && mkdir -p /tmp/osc-media-flag/json && cp $ITEMS/media/pixel.png /tmp/osc-media-flag/
    echo '{"ingester": "upload", "title": "Flag source"}' > /tmp/osc-media-flag/json/media.json
fi
assert_success "media:add --source given on the command line is relative to the working directory, not the JSON file" \
    bash -c "set -o pipefail; cd /tmp/osc-media-flag && $CLI media:add $OBJ2_ID --base-path /var/www/omeka-s --json-file json/media.json --source ./pixel.png --json | jq -e '.ingester == \"upload\"'"
run    "remove the flag test files"                              rm -rf /tmp/osc-media-flag
# a config without a source: only a title, its item sets and media
if [[ $SECTION_SKIP -eq 0 ]]; then
    echo '{"title": "Title only item", "itemSets": ["Paintings"], "media": [{"ingester": "html", "source": "<p>Note</p>"}]}' > /tmp/osc-title-only.json
fi
assert_success "item:import --config without a source creates the item"   bash -c "set -o pipefail; $CLI item:import --config /tmp/osc-title-only.json --json | jq -e '.status == \"created\" or .status == \"exists\"'"
assert_success "the title-only item has its title, item set and media"    bash -c "set -o pipefail; $CLI item:list --limit 1000 --json | jq -e 'any(.[]; .title == \"Title only item\" and .itemSets == 1 and .media == 1)'"
assert_output_contains "a config without a source takes no other properties" "put other properties ('description') in a JSON-LD source" \
    bash -c "echo '{\"title\": \"X\", \"description\": \"Y\"}' > /tmp/osc-title-bad.json && $CLI item:import --config /tmp/osc-title-bad.json"
run    "remove the title-only configs"                           rm -f /tmp/osc-title-only.json /tmp/osc-title-bad.json

# a config file's sources follow the file rules: relative to the config, inside its folder unless --root
ITEM_ROOT=/tmp/osc-item-root
if [[ $SECTION_SKIP -eq 0 ]]; then
    rm -rf $ITEM_ROOT && mkdir -p $ITEM_ROOT/cfg $ITEM_ROOT/data
    cp $ITEMS/item-no-id.jsonld $ITEM_ROOT/data/item.jsonld
    echo "{\"source\": \"$ITEM_ROOT/data/item.jsonld\"}" > $ITEM_ROOT/cfg/abs.json
    echo '{"source": "../data/item.jsonld"}' > $ITEM_ROOT/cfg/up.json
fi
assert_output_contains "item:import --config refuses an absolute source"        "absolute path"    $CLI item:import --config $ITEM_ROOT/cfg/abs.json
assert_output_contains "item:import --config refuses a source outside its folder" "outside the root" $CLI item:import --config $ITEM_ROOT/cfg/up.json
assert_success "item:import --config --root widens it" \
    bash -c "set -o pipefail; $CLI item:import --config $ITEM_ROOT/cfg/up.json --root $ITEM_ROOT --json | jq -e '.status == \"created\" or .status == \"exists\"'"
run    "remove the root config tree"                             rm -rf $ITEM_ROOT
# --site: the item goes to that site only, not to every site that takes new items
run    "add a site for --site"                                    $CLI site:add "Items Site A" --slug osc-items-a --ignore-existing
run    "add a second site that takes new items"                   $CLI site:add "Items Site B" --slug osc-items-b --ignore-existing
assert_success "item:import --site assigns that site"             bash -c "set -o pipefail; $CLI item:import $ITEMS/item-site.jsonld --site osc-items-a --json | jq -e '.status == \"created\" or .status == \"exists\"'"
SITE_ITEM=""
if [[ $SECTION_SKIP -eq 0 ]]; then SITE_ITEM=$($CLI item:list -p dcterms:identifier=item-site --json 2>/dev/null | jq '.[0].id'); fi
assert_output_is "the item is on that site only"                  "osc-items-a"   bash -c "echo \"select group_concat(s.slug) from item_site i join site s on s.id = i.site_id where i.item_id = $SITE_ITEM\" | $SQL"
assert_success "item:import -m takes options after the source" bash -c "set -o pipefail; $CLI item:import $ITEMS/item-media-options.jsonld -m 'html=<p>a\\;b</p>;title=Note' --json | jq -e '.status == \"created\" or .status == \"exists\"'"
if [[ $SECTION_SKIP -eq 0 ]]; then
    OPT_ITEM=$($CLI item:list -p dcterms:identifier=item-media-options --json 2>/dev/null | jq '.[0].id')
fi
assert_output_is "the -m option set the media title" "Note"   bash -c "echo \"$MEDIA_TITLE_SQL (select id from media where item_id = $OPT_ITEM limit 1)\" | $SQL"
assert_output_contains "the -m source kept its escaped semicolon" "<p>a;b</p>"   bash -c "echo \"select data from media where item_id = $OPT_ITEM\" | $SQL | jq -r .html"
run    "remove the media JSON file"                              rm -rf /tmp/osc-media-file
# item:delete / item-set:delete
run    "item-set:import an item set to delete"                    $CLI item-set:import $ITEMS/item-set-delete.jsonld
run    "item:import an item in it, with a file"                   $CLI item:import $ITEMS/item-delete.jsonld -m upload=$ITEMS/media/pixel.png
run    "item:import a second item to delete"                      $CLI item:import $ITEMS/item-delete-2.jsonld
DEL_SET=""; DEL_1=""; DEL_2=""
if [[ $SECTION_SKIP -eq 0 ]]; then
    DEL_SET=$($CLI item-set:list -p dcterms:identifier=item-set-delete --json 2>/dev/null | jq '.[0].id')
    DEL_1=$($CLI item:list -p dcterms:identifier=item-delete --json 2>/dev/null | jq '.[0].id')
    DEL_2=$($CLI item:list -p dcterms:identifier=item-delete-2 --json 2>/dev/null | jq '.[0].id')
fi
COUNT_DEL_2="$CLI item:list -p dcterms:identifier=item-delete-2 --json | jq length"
assert_fail    "item:delete without IDs or filters fails"         $CLI item:delete
assert_output_contains "it says what it needs"                    "Give the IDs of the items to delete"   $CLI item:delete
assert_fail    "item:delete with IDs and filters fails"           $CLI item:delete $DEL_2 -p dcterms:identifier=item-delete-2
assert_fail    "item:delete by filters without --force fails"     $CLI item:delete -p dcterms:identifier=item-delete-2
assert_output_contains "item:delete --dry-run lists the match"    "Would delete item $DEL_2 'Delete me too'"   $CLI item:delete -p dcterms:identifier=item-delete-2 --dry-run
assert_output_is "--dry-run deletes nothing"                      "1"   bash -c "$COUNT_DEL_2"
assert_fail    "a missing ID among others fails"                  $CLI item:delete $DEL_2 999999
assert_output_is "a missing ID deletes nothing"                   "1"   bash -c "$COUNT_DEL_2"
assert_success "--ignore-not-found skips a missing ID"            $CLI item:delete 999999 --ignore-not-found
assert_success "item:delete --dry-run --json lists the matches"   bash -c "set -o pipefail; $CLI item:delete -p dcterms:identifier=item-delete-2 --dry-run --json | jq -e 'length == 1 and .[0].id == $DEL_2'"
assert_success "item:delete by filters with --force --json lists what it deleted" \
    bash -c "set -o pipefail; $CLI item:delete -p dcterms:identifier=item-delete-2 --force --json | jq -e 'length == 1 and .[0].id == $DEL_2'"
assert_output_is "the item matched by the filters is gone"        "0"   bash -c "$COUNT_DEL_2"
assert_success "item-set:delete by ID"                            $CLI item-set:delete $DEL_SET
assert_success "item-set:delete keeps its items"                  bash -c "set -o pipefail; $CLI item:list -p dcterms:identifier=item-delete --json | jq -e 'length == 1 and .[0].itemSets == 0'"
FILES_BEFORE=0
if [[ $SECTION_SKIP -eq 0 ]]; then FILES_BEFORE=$(find /var/www/omeka-s/files/original -type f | wc -l); fi
assert_success "item:delete by ID"                                $CLI item:delete $DEL_1
assert_output_is "the deleted item's file is gone"                "$((FILES_BEFORE - 1))"   bash -c "find /var/www/omeka-s/files/original -type f | wc -l"

# ── config ───────────────────────────────────────────────────────

section "Configuration"

# Global settings only: there is no CLI to create a site or seed per-site/user settings, so the
# scoped (site_setting / user_setting) path is covered by the unit tests instead.
CFG=/tmp/osc-cfg
run "clean config export dir"                                      rm -rf "$CFG"

assert_success       "config:set seeds a global test key"          $CLI config:set osc_integration_key before

# config:list, config:modules and config:themes; set up a module and a site using the default theme,
# so this also works when the section runs on its own
run "make sure Common is installed"                                 $CLI module:download common --install
run "add a site, so a theme is active"                              $CLI site:add "Config Site" --slug osc-config --ignore-existing
assert_output_is "config:list with a name shows only that setting" '{"osc_integration_key":"before"}' \
    bash -c "set -o pipefail; $CLI config:list osc_integration_key | jq -c ."
assert_output_is "config:list ignores case" '["osc_integration_key"]' \
    bash -c "set -o pipefail; $CLI config:list OSC_INTEGRATION | jq -c keys"
assert_success "config:list without a name lists all settings" \
    bash -c "set -o pipefail; $CLI config:list | jq -e 'has(\"administrator_email\")'"
assert_success "config:modules --json has an id, version and state per module" \
    bash -c "set -o pipefail; $CLI config:modules --json | jq -e 'length > 0 and all(.[]; has(\"id\") and has(\"version\") and has(\"state\"))'"
assert_success "config:modules --installed --json lists only installed modules" \
    bash -c "set -o pipefail; $CLI config:modules --installed --json | jq -e 'any(.[]; .id == \"Common\") and all(.[]; .state == \"active\" or .state == \"not_active\")'"
assert_success "config:modules --installed --env matches the JSON" \
    bash -c "set -o pipefail; env=\$($CLI config:modules --installed --env) && json=\$($CLI config:modules --installed --json | jq -r 'map(\"\(.id):\(.version)\") | join(\" \")') && test -n \"\$env\" && test \"\$env\" = \"\$json\""
assert_success "config:themes --json lists the default theme" \
    bash -c "set -o pipefail; $CLI config:themes --json | jq -e 'any(.[]; .id == \"default\")'"
assert_success "config:themes --active --json lists only active themes" \
    bash -c "set -o pipefail; $CLI config:themes --active --json | jq -e 'any(.[]; .id == \"default\") and all(.[]; .active == true)'"
assert_output_contains "config:themes --active --env lists the default theme" "default:"  $CLI config:themes --active --env
run "remove the site"                                               $CLI site:delete osc-config --ignore-not-found
assert_success       "config:export writes files"                  $CLI config:export "$CFG"
assert_success       "config:export wrote core.setting.jsonc"      test -f "$CFG/core.setting.jsonc"
assert_output_contains "exported core file contains the test key"  "osc_integration_key"  cat "$CFG/core.setting.jsonc"
assert_output_contains "exported core file carries the version key" '"version"'           cat "$CFG/core.setting.jsonc"

# Merge import round-trip: edit the value on disk, import, confirm it landed. Importing the core
# file also exercises the protected-key guard (core "version" must be skipped without --force).
run                    "edit the exported value on disk"           bash -c "sed -i 's/\"before\"/\"after\"/' $CFG/core.setting.jsonc"
assert_output_contains "config:import skips the protected version key"  "protected key 'version'"  $CLI config:import "$CFG/core.setting.jsonc"
assert_output_contains "config:get reflects the merged value"      "after"  $CLI config:get osc_integration_key

# --dry-run must not change anything.
run                    "edit the exported value again (not to be applied)"  bash -c "sed -i 's/\"after\"/\"dryrun\"/' $CFG/core.setting.jsonc"
assert_success         "config:import --dry-run runs"              $CLI config:import "$CFG/core.setting.jsonc" --dry-run
assert_output_contains "config:get is unchanged after --dry-run"   "after"  $CLI config:get osc_integration_key

# --strict escalates a version mismatch to an error (and the transaction rolls back).
run                    "doctor the omeka version in the exported core file"  bash -c "sed -i 's/\"omekaVersion\": \"[^\"]*\"/\"omekaVersion\": \"0.0.0\"/' $CFG/core.setting.jsonc"
assert_fail            "config:import --strict fails on a version mismatch"  $CLI config:import "$CFG/core.setting.jsonc" --strict
assert_output_contains "config:get is unchanged after the failed --strict import"  "after"  $CLI config:get osc_integration_key

# --prune deletes a scope key that the file no longer contains.
assert_success         "config:set an extra core key to be pruned"  $CLI config:set osc_prune_me doomed
run                    "regenerate a clean export"                 bash -c "rm -rf $CFG && $CLI config:export $CFG"
run                    "remove the prune key from the exported file"  bash -c "grep -v osc_prune_me $CFG/core.setting.jsonc > $CFG/core.tmp && mv $CFG/core.tmp $CFG/core.setting.jsonc"
assert_success         "config:import --prune applies"             $CLI config:import "$CFG/core.setting.jsonc" --prune
assert_fail            "the pruned key is gone"                     $CLI config:get osc_prune_me
assert_output_contains "the untouched key survives the prune"      "after"  $CLI config:get osc_integration_key

# Invalid sources.
assert_fail            "config:import of a nonexistent file fails"  $CLI config:import /tmp/nonexistent.jsonc
assert_fail            "config:export with an invalid --scope fails" $CLI config:export "$CFG" --scope bogus

run                    "clean up config test dir"                  rm -rf "$CFG"

# ── database ─────────────────────────────────────────────────────────────────

section "Database"

DB_DIR=/tmp/osc-db-tests
ROOT_SQL="mysql -u root -proot -h db -N"
OMEKA_SQL="mysql -u omeka -pomeka -h db -N"
run "clean the dump dir"                                            bash -c "rm -rf $DB_DIR && mkdir $DB_DIR"
run "add a job row and a session row"                               bash -c "$ROOT_SQL omeka -e \"INSERT INTO job (class, started) VALUES ('OscIntegrationJob', NOW()); REPLACE INTO session (id, data, modified) VALUES ('osc-integration', 'x', 0)\""

SQL_ITEM=/app/omeka-s-cli/tests/fixtures/items/item-sql-title.jsonld
SQL_ITEM_TITLE="$CLI item:export \$($CLI item:list -p dcterms:identifier=osc-db-sql-title --json | jq '.[0].id') | jq -r '.\"dcterms:title\"[0].\"@value\"'"
run "import an item whose title looks like SQL"                     $CLI item:import "$SQL_ITEM"
run "keep its title"                                                bash -c "$SQL_ITEM_TITLE > $DB_DIR/title.before"
assert_success         "its title has a line that starts like USE"  grep -q '^USE x;$' "$DB_DIR/title.before"

# export
assert_success         "db:export writes a dump file"               $CLI db:export "$DB_DIR/a.sql"
assert_output_is       "the dump file is private (600)"             "600"  stat -c %a "$DB_DIR/a.sql"
assert_fail            "the dump names no database"                 grep -qE '^(USE |CREATE DATABASE)' "$DB_DIR/a.sql"
assert_success         "the dump has the job rows"                  grep -q 'INSERT INTO `job`' "$DB_DIR/a.sql"
assert_fail            "the dump leaves out the session rows"       grep -q 'INSERT INTO `session`' "$DB_DIR/a.sql"
assert_success         "a .gz name gives a gzip dump"               bash -c "$CLI db:export $DB_DIR/a.sql.gz && gzip -t $DB_DIR/a.sql.gz"
assert_output_contains "db:export - writes the dump to stdout"      "dump"  bash -c "$CLI db:export - 2>/dev/null | head -n 3"
assert_output_contains "a second export to the same file is refused" "already exists"  $CLI db:export "$DB_DIR/a.sql"
assert_success         "--force overwrites it"                      $CLI db:export "$DB_DIR/a.sql" --force
assert_output_contains "a file inside the Omeka S folder is refused" "inside the Omeka S folder" \
    bash -c "cd /var/www/omeka-s && $CLI db:export ./x.sql"
assert_fail            "and nothing was written there"              test -e /var/www/omeka-s/x.sql
assert_output_contains "--exclude-data with an unknown table is refused" "Unknown table(s) in --exclude-data: nope"  $CLI db:export "$DB_DIR/b.sql" --exclude-data nope
assert_fail            "and left no file"                           test -e "$DB_DIR/b.sql"
assert_success         "--exclude-data job leaves out the job rows" \
    bash -c "$CLI db:export $DB_DIR/c.sql --exclude-data job && grep -q 'CREATE TABLE \`job\`' $DB_DIR/c.sql && ! grep -q 'INSERT INTO \`job\`' $DB_DIR/c.sql"

# import: the same instance
ITEM_COUNT="SELECT COUNT(*) FROM item"
TABLE_EXISTS="SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME ="
ITEMS_BEFORE=$($ROOT_SQL omeka -e "$ITEM_COUNT" 2>/dev/null || true)
run "add a table after the export"                                  $ROOT_SQL omeka -e 'CREATE TABLE osc_leftover (id int)'
assert_success         "db:import --force restores the export"     $CLI db:import --force "$DB_DIR/a.sql.gz"
assert_output_is       "the items are the same"                     "$ITEMS_BEFORE"  $ROOT_SQL omeka -e "$ITEM_COUNT"
assert_output_is       "a table added after the export is gone"     "0"  $ROOT_SQL omeka -e "$TABLE_EXISTS 'osc_leftover'"
assert_success         "a title that looks like SQL is unchanged"   bash -c "$SQL_ITEM_TITLE | cmp - $DB_DIR/title.before"
run "add a marker table"                                            $ROOT_SQL omeka -e 'CREATE TABLE osc_marker (id int)'
run "cut the gzip dump short"                                       bash -c "head -c 2000 $DB_DIR/a.sql.gz > $DB_DIR/cut.sql.gz"
assert_output_contains "a truncated dump is refused"                "not a complete gzip file"  $CLI db:import --force "$DB_DIR/cut.sql.gz"
assert_output_is       "a truncated dump leaves the database alone" "1"  $ROOT_SQL omeka -e "$TABLE_EXISTS 'osc_marker'"
run "drop the marker table"                                         $ROOT_SQL omeka -e 'DROP TABLE osc_marker'
assert_output_contains "without a terminal db:import needs --force" "confirm with --force"  bash -c "$CLI db:import $DB_DIR/a.sql.gz < /dev/null"

assert_success         "db:export - | db:import - --force"          bash -c "set -o pipefail; $CLI db:export - | $CLI db:import - --force"
assert_output_is       "the items are still the same"               "$ITEMS_BEFORE"  $ROOT_SQL omeka -e "$ITEM_COUNT"
assert_output_contains "db:import - without --force is refused"     "needs --force"  bash -c "echo x | $CLI db:import -"
assert_success         "db:export --gzip - | db:import - --force"   bash -c "set -o pipefail; $CLI db:export --gzip - | $CLI db:import - --force"
assert_output_contains "a --gzip pipe cut short is refused"         "not a complete gzip file"  bash -c "$CLI db:export --gzip - 2>/dev/null | head -c 3000 | $CLI db:import - --force"
assert_output_contains "db:export - to a full disk fails"           "Could not write the dump"  bash -c "$CLI db:export - > /dev/full"
run "append a second gzip member that adds a table"                 bash -c "cp $DB_DIR/a.sql.gz $DB_DIR/members.sql.gz && echo 'CREATE TABLE osc_member2 (id int);' | gzip >> $DB_DIR/members.sql.gz"
assert_success         "db:import --force a two-member gzip"        $CLI db:import --force "$DB_DIR/members.sql.gz"
assert_output_is       "the second member was read"                 "1"  $ROOT_SQL omeka -e "$TABLE_EXISTS 'osc_member2'"
run "write a ~/.my.cnf that points at another server"               bash -c "mkdir -p $DB_DIR/home && printf '[client]\nhost=nowhere.invalid\nuser=nobody\npassword=wrong\n' > $DB_DIR/home/.my.cnf"
assert_success         "a ~/.my.cnf does not override database.ini" bash -c "HOME=$DB_DIR/home $CLI db:export $DB_DIR/mycnf.sql && HOME=$DB_DIR/home $CLI db:import --force $DB_DIR/mycnf.sql"

# import: another database name (dev to production), a second instance on the same code
T=/tmp/osc-db-target
run "create database omeka_dbtarget"                                $ROOT_SQL -e "DROP DATABASE IF EXISTS omeka_dbtarget; CREATE DATABASE omeka_dbtarget; GRANT ALL ON omeka_dbtarget.* TO 'omeka'@'%'"
run "lay out the second instance"                                   bash -c "rm -rf $T && mkdir -p $T/config && for e in /var/www/omeka-s/* /var/www/omeka-s/.[!.]*; do [ -e \"\$e\" ] && [ \"\$(basename \"\$e\")\" != config ] && ln -s \"\$e\" $T/; done; for f in /var/www/omeka-s/config/*; do [ \"\$(basename \"\$f\")\" != database.ini ] && cp -r \"\$f\" $T/config/; done; true"
assert_success         "config:create-db-ini for the second instance" $CLI --base-path "$T" config:create-db-ini -H db -d omeka_dbtarget -u omeka -p omeka
assert_success         "db:import into a database of another name"  $CLI --base-path "$T" db:import --force "$DB_DIR/a.sql.gz"
assert_output_is       "it holds the same items"                    "$ITEMS_BEFORE"  $ROOT_SQL omeka_dbtarget -e "$ITEM_COUNT"
assert_output_is       "and omeka is unchanged"                     "$ITEMS_BEFORE"  $ROOT_SQL omeka -e "$ITEM_COUNT"

# import: an administrator's dump (mysqldump --databases, a view defined by root)
run "add a view as root"                                            $ROOT_SQL omeka -e 'CREATE VIEW osc_view AS SELECT id FROM item'
run "an administrator dumps omeka"                                  bash -c "mysqldump -u root -proot -h db --databases omeka > $DB_DIR/admin.sql"
assert_success         "an administrator's dump loads"              $CLI --base-path "$T" db:import --force "$DB_DIR/admin.sql"
assert_output_is       "with its view"                              "1"  $ROOT_SQL omeka_dbtarget -e "$TABLE_EXISTS 'osc_view'"
assert_output_is       "whose DEFINER is the importing user"        "omeka@%"  $ROOT_SQL -e "SELECT DEFINER FROM information_schema.VIEWS WHERE TABLE_SCHEMA = 'omeka_dbtarget' AND TABLE_NAME = 'osc_view'"
assert_output_is       "and which the Omeka S user can read"        "$ITEMS_BEFORE"  $OMEKA_SQL omeka_dbtarget -e 'SELECT COUNT(*) FROM osc_view'
assert_output_is       "and omeka is unchanged"                     "$ITEMS_BEFORE"  $ROOT_SQL omeka -e "$ITEM_COUNT"
run "drop the view in omeka"                                        $ROOT_SQL omeka -e 'DROP VIEW osc_view'
run "an administrator dumps two databases"                          bash -c "mysqldump -u root -proot -h db --databases omeka omeka_dbtarget > $DB_DIR/two.sql"
assert_output_contains "a dump of several databases is refused"    "holds several databases"  $CLI --base-path "$T" db:import --force "$DB_DIR/two.sql"
assert_output_is       "and omeka_dbtarget is unchanged"            "1"  $ROOT_SQL omeka_dbtarget -e "$TABLE_EXISTS 'osc_view'"

# import: the database needs a module that is not in modules/
run "add a module row to omeka_dbtarget"                            $ROOT_SQL omeka_dbtarget -e "INSERT INTO module (id, is_active, version) VALUES ('NoSuchModule', 1, '1.0.0')"
assert_success         "db:export of the second instance"           $CLI --base-path "$T" db:export "$DB_DIR/target.sql"
assert_output_contains "a module missing from modules/ is reported" "Module NoSuchModule 1.0.0 is in the database but not in modules/"  $CLI --base-path "$T" db:import --force "$DB_DIR/target.sql"

# a password with # (and a quote and a backslash)
HASH_PASSWORD='p#ss"w\rd'
if [[ $SECTION_SKIP -eq 0 ]]; then
    cat > "$DB_DIR/hash-user.sql" <<'SQL'
DROP USER IF EXISTS 'osc_hash'@'%';
CREATE USER 'osc_hash'@'%' IDENTIFIED BY 'p#ss"w\\rd';
GRANT ALL ON omeka_dbtarget.* TO 'osc_hash'@'%';
SQL
fi
run "create user osc_hash"                                          bash -c "$ROOT_SQL < $DB_DIR/hash-user.sql"
assert_success         "config:create-db-ini with that password"    $CLI --base-path "$T" config:create-db-ini -H db -d omeka_dbtarget -u osc_hash -p "$HASH_PASSWORD"
assert_success         "a password with # works for db:export"      $CLI --base-path "$T" db:export "$DB_DIR/hash.sql"
assert_success         "and for db:import"                          $CLI --base-path "$T" db:import --force "$DB_DIR/hash.sql"

# an interrupted run leaves no temporary file (the credentials file holds the password) and no client
if [[ $SECTION_SKIP -eq 0 ]]; then
    printf 'CREATE TABLE osc_slow (id int);\nSELECT SLEEP(8);\n' > "$DB_DIR/slow.sql"
    mkdir -p "$DB_DIR/tmp"
fi
assert_output_is       "Ctrl-C during the load exits with 130"      "130"  bash -c "TMPDIR=$DB_DIR/tmp $CLI --base-path $T db:import --force $DB_DIR/slow.sql >/dev/null 2>&1 & pid=\$!; sleep 3; kill -INT \$pid; wait \$pid; echo \$?"
assert_output_is       "and leaves no credentials file"             ""  ls -A "$DB_DIR/tmp"
assert_fail            "and no client running"                      pgrep -f -- "--defaults-file=$DB_DIR/tmp"
assert_output_is       "kill while reading standard input exits with 143" "143"  bash -c "(cat $DB_DIR/slow.sql; sleep 5) | TMPDIR=$DB_DIR/tmp $CLI --base-path $T db:import - --force >/dev/null 2>&1 & pid=\$!; sleep 2; kill -TERM \$pid; wait \$pid; echo \$?"
assert_output_is       "and leaves no copy of standard input"       ""  ls -A "$DB_DIR/tmp"

# the check after the load opens its own connection: the import's first one may be closed by then (wait_timeout)
if [[ $SECTION_SKIP -eq 0 ]]; then
    cat > "$DB_DIR/close-idle.sh" <<'SH'
# close the idle connections to omeka_dbtarget, as the server does after wait_timeout
mysql -u root -proot -h db -N -e "SELECT ID FROM information_schema.PROCESSLIST WHERE DB = 'omeka_dbtarget' AND COMMAND = 'Sleep'" \
    | xargs -r -I{} mysql -u root -proot -h db -e 'KILL CONNECTION {}'
SH
fi
assert_success         "an import whose first connection closed during the load succeeds" \
    bash -c "$CLI --base-path $T db:import --force $DB_DIR/slow.sql & pid=\$!; sleep 3; bash $DB_DIR/close-idle.sh; wait \$pid"

# db:clear on the second instance (its database.ini, read by the db commands)
assert_output_contains "without a terminal db:clear needs --force"  "confirm with --force"  bash -c "$CLI --base-path $T db:clear < /dev/null"
assert_success         "db:clear --force empties the database"      $CLI --base-path "$T" db:clear --force
assert_output_is       "nothing is left in it"                      "0"  $ROOT_SQL -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'omeka_dbtarget'"
assert_output_is       "and omeka is unchanged"                     "$ITEMS_BEFORE"  $ROOT_SQL omeka -e "$ITEM_COUNT"

# clean up: omeka as it was before the section
run "restore omeka from the first export"                           $CLI db:import --force "$DB_DIR/a.sql.gz"
run "remove the item whose title looks like SQL"                    bash -c "$CLI item:delete \$($CLI item:list -p dcterms:identifier=osc-db-sql-title --json | jq '.[0].id')"
run "remove the test rows"                                          bash -c "$ROOT_SQL omeka -e \"DELETE FROM job WHERE class = 'OscIntegrationJob'; DELETE FROM session WHERE id = 'osc-integration'\""
run "drop omeka_dbtarget and osc_hash"                              $ROOT_SQL -e "DROP DATABASE IF EXISTS omeka_dbtarget; DROP USER IF EXISTS 'osc_hash'@'%'"
run "remove the second instance and the dumps"                      rm -rf "$T" "$DB_DIR"

# ── dummy data ───────────────────────────────────────────────────────────────

section "Dummy data"
assert_success "dummy:create-items creates 5 items"             $CLI dummy:create-items -n 5
assert_success "dummy:create-item-sets creates 2 item sets"     $CLI dummy:create-item-sets -n 2
assert_success "dummy:create-items creates 5 items from local config"             $CLI dummy:create-items -n 5 --config /app/omeka-s-cli/examples/dummy/item.json
assert_success "dummy:create-item-sets creates 5 items from remote config"             $CLI dummy:create-item-sets -n 5 --config https://raw.githubusercontent.com/GhentCDH/Omeka-S-Cli/refs/heads/main/examples/dummy/item-set.json
assert_fail    "dummy:create-items with invalid config must fail"   $CLI dummy:create-items --config /tmp/nonexistent.json

# ── blueprints ───────────────────────────────────────────────────────────────

section "Blueprints"

BP=/app/omeka-s-cli/examples/blueprint/site.blueprint.jsonc
# the example's resource template lives in ../resource-template, outside the blueprint's directory
BP_ROOT=(--root /app/omeka-s-cli/examples)

# whether Omeka S is installed is core:status's answer, never the deploy's own query. A real copy: Omeka S
# finds its folder from its own bootstrap.php, so a symlinked layout would read the original's database.ini.
# Stock Omeka S ignores `driver` (always pdo_mysql), so a SQLite database.ini is a database it can't reach.
C=/tmp/osc-bp-copy
run "copy the instance"                                             bash -c "rm -rf $C && cp -a /var/www/omeka-s $C"
run "give the copy a wrong database password"                      bash -c "printf 'user = \"omeka\"\npassword = \"wrong\"\ndbname = \"omeka\"\nhost = \"db\"\n' > $C/config/database.ini"
assert_output_is       "core:status --is-installed exits 255 when the database can't be reached" "255" \
    bash -c "$CLI --base-path $C core:status --is-installed >/dev/null 2>&1; echo \$?"
assert_output_contains "and says why"                               "Cannot connect to the database of Omeka S"  $CLI --base-path "$C" core:status --is-installed
assert_output_contains "blueprint:deploy --skip core says it could not check" "Could not check whether Omeka S is installed" \
    $CLI --base-path "$C" blueprint:deploy "$BP" --skip core --force "${BP_ROOT[@]}"
run "give the copy a SQLite database.ini"                          bash -c "printf 'driver = \"pdo_sqlite\"\npath = \"$C/omeka.db\"\n' > $C/config/database.ini"
assert_output_contains "with another driver, blueprint:deploy --skip core asks Omeka S" "Could not check whether Omeka S is installed" \
    $CLI --base-path "$C" blueprint:deploy "$BP" --skip core --force "${BP_ROOT[@]}"
assert_fail            "and never reads database.ini itself" \
    bash -c "$CLI --base-path $C blueprint:deploy $BP --skip core --force ${BP_ROOT[*]} 2>&1 | grep -q 'The database name is required'"
assert_output_contains "db:export refuses another driver"           "only MySQL and MariaDB"  $CLI --base-path "$C" db:export /tmp/osc-sqlite.sql
run "remove the copy"                                               rm -rf "$C" /tmp/osc-sqlite.sql

assert_output_contains "blueprint:validate rejects a reference outside the root" "outside the root" \
    $CLI blueprint:validate "$BP"
assert_success "blueprint:validate accepts the example blueprint with --root" $CLI blueprint:validate "$BP" "${BP_ROOT[@]}"
assert_success "blueprint:validate accepts a standalone module partial"    $CLI blueprint:validate /app/omeka-s-cli/examples/blueprint/modules.extra.jsonc --as modules

if [[ $SECTION_SKIP -eq 0 ]]; then
    printf '{ "modules": [ { "name": "X", "state": "nope" } ] }' > /tmp/bad.blueprint.json
fi
assert_fail    "blueprint:validate rejects an invalid blueprint"           $CLI blueprint:validate /tmp/bad.blueprint.json

assert_success "blueprint:deploy --dry-run makes no changes"               $CLI blueprint:deploy "$BP" --dry-run "${BP_ROOT[@]}"
# the suite's instance is already installed, so a deploy that includes the core phase must refuse
assert_fail    "blueprint:deploy onto an installed instance needs --force"  $CLI blueprint:deploy "$BP" --skip core "${BP_ROOT[@]}"
assert_success "blueprint:deploy --skip core --force syncs the blueprint"   $CLI blueprint:deploy "$BP" --skip core --force "${BP_ROOT[@]}"
assert_output_is "blueprint:deploy applied the installation_title setting" '"Blueprint Demo"'  $CLI config:get installation_title
assert_success "blueprint:deploy is idempotent on a second run"            $CLI blueprint:deploy "$BP" --skip core --force "${BP_ROOT[@]}"

# content: item sets and items, in the shared simple notation and as the CLI's JSON-LD entries
CONTENT_BP=/app/omeka-s-cli/examples/blueprint/content.blueprint.jsonc
assert_success "blueprint:deploy imports item sets and items"              $CLI blueprint:deploy $CONTENT_BP --skip core --force
assert_success "both item sets are there"                                  bash -c "set -o pipefail; $CLI item-set:list --limit 1000 --json | jq -e '[.[] | select(.title == \"BP Drawings\" or .title == \"BP Prints\")] | length == 2'"
assert_success "the items have their item sets and media (upload, simple url, html)" \
    bash -c "set -o pipefail; $CLI item:list --limit 1000 --json | jq -e '[.[] | select((.title == \"BP Simple Sketch\" and .media == 1 and .itemSets == 1) or (.title == \"BP Print 1\" and .media == 2 and .itemSets == 1) or (.title == \"BP Print 2\" and .itemSets == 1) or (.title == \"BP Title Only\" and .media == 1 and .itemSets == 1))] | length == 4'"
CONTENT_ITEMS=""
if [[ $SECTION_SKIP -eq 0 ]]; then CONTENT_ITEMS=$($CLI item:list --limit 1000 --json 2>/dev/null | jq 'length'); fi
assert_output_is "a simple item without sites is on the default site only" "1" \
    bash -c "echo \"select count(*) from item_site i join item it on it.id = i.item_id join resource r on r.id = it.id where r.title = 'BP Simple Sketch' and i.site_id = (select json_unquote(value) from setting where id = 'default_site') and (select count(*) from item_site i2 where i2.item_id = it.id) = 1\" | mysql --raw -u root -proot -h db -N omeka"
assert_output_is "an entry's sites (by title) replace its file's sites" "bp-archive" \
    bash -c "echo \"select group_concat(s.slug) from item_site i join site s on s.id = i.site_id join resource r on r.id = i.item_id where r.title = 'BP Print 2'\" | mysql --raw -u root -proot -h db -N omeka"
assert_output_contains "a second deploy skips what exists"               "already exists"   $CLI blueprint:deploy $CONTENT_BP --skip core --force
assert_output_is "a second deploy adds no items"                           "$CONTENT_ITEMS"   bash -c "$CLI item:list --limit 1000 --json | jq 'length'"
assert_success "--skip items skips the items phase"                        bash -c "$CLI blueprint:deploy $CONTENT_BP --skip core,items --force 2>&1 | grep -q 'Items.*skipped (--skip)'"
# the shared format's source entries (spec v0.2.0): a portable JSON-LD file with title, sites and media
SOURCES_BP=/app/omeka-s-cli/examples/blueprint/content-sources.blueprint.jsonc
assert_success "blueprint:validate accepts shared source entries"           $CLI blueprint:validate $SOURCES_BP
assert_success "blueprint:deploy imports shared source entries"             $CLI blueprint:deploy $SOURCES_BP --skip core --force
assert_success "the source item set and both items are there" \
    bash -c "set -o pipefail; $CLI item:list --limit 1000 --json | jq -e '[.[] | select((.title == \"BP Harbour\" and .media == 1 and .itemSets == 1) or (.title == \"BP Street\" and .itemSets == 1))] | length == 2'"
assert_output_is "a shared source item gets its sites" "bp-harbour-site" \
    bash -c "echo \"select group_concat(s.slug) from item_site i join site s on s.id = i.site_id join resource r on r.id = i.item_id where r.title = 'BP Harbour'\" | mysql --raw -u root -proot -h db -N omeka"
SOURCES_ITEMS=""
if [[ $SECTION_SKIP -eq 0 ]]; then SOURCES_ITEMS=$($CLI item:list --limit 1000 --json 2>/dev/null | jq 'length'); fi
assert_output_contains "a second deploy skips the source entries"           "already exists"   $CLI blueprint:deploy $SOURCES_BP --skip core --force
assert_output_is "a second deploy adds no source items"                     "$SOURCES_ITEMS"   bash -c "$CLI item:list --limit 1000 --json | jq 'length'"
run            "remove a sources bundle left by an earlier run"             rm -rf /tmp/bp-sources-bundle
assert_success "blueprint:bundle bundles shared source entries"             $CLI blueprint:bundle $SOURCES_BP /tmp/bp-sources-bundle
assert_success "the sources bundle holds the files and is self-contained" \
    bash -c "test -f /tmp/bp-sources-bundle/items/bp-harbour.jsonld && test -f /tmp/bp-sources-bundle/item-sets/bp-photographs.jsonld && test -f /tmp/bp-sources-bundle/media/pixel.png && $CLI blueprint:validate /tmp/bp-sources-bundle/blueprint.json --self-contained"
run            "remove the sources bundle"                                  rm -rf /tmp/bp-sources-bundle
# onError: skip leaves a failing entry out, the deploy goes on and succeeds; without it the deploy stops
SKIP_BP=/app/omeka-s-cli/examples/blueprint/content-skip.blueprint.jsonc
assert_output_contains "blueprint:validate warns about an undeclared item set" "item set 'BP Nowhere' is not declared"   $CLI blueprint:validate $SKIP_BP
assert_success "blueprint:deploy skips the entries that fail with onError: skip" $CLI blueprint:deploy $SKIP_BP --skip core --force
assert_output_contains "blueprint:deploy lists the skipped entries"          "Skipped 2 entries (onError: skip)"   $CLI blueprint:deploy $SKIP_BP --skip core --force
assert_success "the required item is there, the skipped ones are not"       bash -c "set -o pipefail; $CLI item:list --limit 1000 --json | jq -e 'any(.[]; .title == \"BP Required\" and .itemSets == 1) and all(.[]; .title != \"BP Orphan\" and .title != \"BP Undeclared\")'"
run            "write the skip blueprint without onError"                   bash -c "rm -rf /tmp/bp-content-fail && mkdir -p /tmp/bp-content-fail/content/items && cp /app/omeka-s-cli/examples/blueprint/content/items/bp-orphan.jsonld /tmp/bp-content-fail/content/items/ && grep -v '^ *//' $SKIP_BP | jq '(.\"x-omeka-s-cli\".items[] | select(.onError)) |= del(.onError)' > /tmp/bp-content-fail/blueprint.json"
assert_fail    "without onError a failing entry stops the deploy"           $CLI blueprint:deploy /tmp/bp-content-fail/blueprint.json --skip core --force
assert_output_contains "the deploy stops on the failing entry's error"       'dcterms:identifier = "bp-set-missing" not found'   $CLI blueprint:deploy /tmp/bp-content-fail/blueprint.json --skip core --force
run            "remove the blueprint without onError"                       rm -rf /tmp/bp-content-fail
run            "remove a content bundle left by an earlier run"           rm -rf /tmp/bp-content-bundle
assert_success "blueprint:bundle bundles item sets, items and media"      $CLI blueprint:bundle $CONTENT_BP /tmp/bp-content-bundle
assert_success "the content bundle is self-contained"                      $CLI blueprint:validate /tmp/bp-content-bundle/blueprint.json --self-contained
assert_success "the bundle holds the JSON-LD files and the media files"   bash -c "test -f /tmp/bp-content-bundle/items/bp-print-1.jsonld && test -f /tmp/bp-content-bundle/item-sets/bp-prints.jsonld && test \$(ls /tmp/bp-content-bundle/media | wc -l) -eq 3"
assert_success "a link media stays a link in the bundle"                   bash -c "jq -e '.\"x-omeka-s-cli\".items[0].media[1].ingester == \"html\"' /tmp/bp-content-bundle/blueprint.json"
run            "remove the content bundle"                                 rm -rf /tmp/bp-content-bundle
# a remote blueprint: its relative media are files next to it, so they are bundled too
CONTENT_SERVER=""
if [[ $SECTION_SKIP -eq 0 ]]; then
    php -S 127.0.0.1:8766 -t /app/omeka-s-cli/examples/blueprint > /dev/null 2>&1 &
    CONTENT_SERVER=$!
    sleep 1
fi
run            "remove a remote content bundle left by an earlier run"    rm -rf /tmp/bp-content-remote
assert_success "blueprint:bundle bundles a remote blueprint's relative media" $CLI blueprint:bundle http://127.0.0.1:8766/content.blueprint.jsonc /tmp/bp-content-remote
assert_success "the remote bundle holds the media files"                    bash -c "test \$(ls /tmp/bp-content-remote/media | wc -l) -eq 3 && jq -e '.items[0].media[0].url | startswith(\"./media/\")' /tmp/bp-content-remote/blueprint.json"
assert_output_contains "--root with a remote blueprint is refused" "root only applies to a local file" \
    $CLI blueprint:validate http://127.0.0.1:8766/content.blueprint.jsonc --root /tmp
if [[ -n "$CONTENT_SERVER" ]]; then kill "$CONTENT_SERVER" 2>/dev/null || true; fi
run            "remove the remote content bundle"                          rm -rf /tmp/bp-content-remote

# files: a relative source resolves against the blueprint, not the working directory
if [[ $SECTION_SKIP -eq 0 ]]; then
    mkdir -p /tmp/bp-files
    echo 'hello' > /tmp/bp-files/hello.txt
    printf '[ { "source": "./hello.txt", "destination": "files/blueprint/hello.txt" } ]' > /tmp/bp-files/files.jsonc
    printf '{ "files": [ { "$import": "./files.jsonc" } ] }' > /tmp/bp-files/files.blueprint.json
fi
assert_success "blueprint:validate accepts a standalone files partial"     $CLI blueprint:validate /tmp/bp-files/files.jsonc --as files
assert_success "blueprint:deploy places files in the Omeka S root"         $CLI blueprint:deploy /tmp/bp-files/files.blueprint.json --skip core --force
assert_output_is "the file has the source content" "hello"                 cat /var/www/omeka-s/files/blueprint/hello.txt

# references: absolute paths are rejected, ../ may not leave the blueprint root unless --root widens it
if [[ $SECTION_SKIP -eq 0 ]]; then
    mkdir -p /tmp/bp-files/site
    printf '{ "files": [ { "source": "/tmp/bp-files/hello.txt", "destination": "files/blueprint/abs.txt" } ] }' \
        > /tmp/bp-files/absolute.blueprint.json
    printf '{ "files": [ { "$import": "../files.jsonc" } ] }' > /tmp/bp-files/site/escape.blueprint.json
fi
assert_output_contains "blueprint:validate rejects an absolute source path" "absolute path" \
    $CLI blueprint:validate /tmp/bp-files/absolute.blueprint.json
assert_output_contains "blueprint:validate rejects an \$import leaving the root" "outside the root" \
    $CLI blueprint:validate /tmp/bp-files/site/escape.blueprint.json
assert_success "blueprint:validate accepts it with a wider --root"         $CLI blueprint:validate /tmp/bp-files/site/escape.blueprint.json --root /tmp/bp-files

# a module from a local zip release, resolved against the blueprint
if [[ $SECTION_SKIP -eq 0 ]]; then
    mkdir -p /tmp/bp-files/zips
    if [[ ! -f /tmp/bp-files/zips/CustomVocab.zip ]]; then
        rm -rf /tmp/bp-files/zips/CustomVocab
        git clone -q --depth 1 https://github.com/omeka-s-modules/CustomVocab.git /tmp/bp-files/zips/CustomVocab
        (cd /tmp/bp-files/zips && zip -qr CustomVocab.zip CustomVocab)
    fi
    printf '{ "modules": [ { "name": "CustomVocab", "state": "download", "source": "./zips/CustomVocab.zip" } ] }' \
        > /tmp/bp-files/zip.blueprint.json
fi
run            "remove a module left by an earlier run"                    $CLI module:delete CustomVocab --force --ignore-not-found
assert_success "blueprint:deploy downloads a module from a local zip"      $CLI blueprint:deploy /tmp/bp-files/zip.blueprint.json --skip core --force
assert_output_contains "the module is on disk, not installed" "not_installed"  $CLI module:status CustomVocab
run            "delete the module from the local zip"                      $CLI module:delete CustomVocab --force

# files from URLs: a plain copy, and a ZIP whose single top-level directory is stripped on extract
SPEC=https://omeka-s-contrib.github.io/omeka-s-blueprints/schema/v0/blueprint-schema.json
if [[ $SECTION_SKIP -eq 0 ]]; then
    cat > /tmp/bp-files/remote.blueprint.json <<JSON
{ "files": [
    { "source": "$SPEC", "destination": "files/blueprint/schema.json" },
    { "source": "https://github.com/omeka-s-contrib/omeka-s-blueprints/archive/refs/tags/v0.1.0.zip",
      "destination": "files/blueprint-zip", "extract": true }
] }
JSON
fi
assert_success "blueprint:deploy places files from URLs"                   $CLI blueprint:deploy /tmp/bp-files/remote.blueprint.json --skip core --force
assert_output_is "the copied URL has the source content" "$SPEC"           jq -r '.["$id"]' /var/www/omeka-s/files/blueprint/schema.json
assert_success "the extracted ZIP lost its top-level directory"            test -f /var/www/omeka-s/files/blueprint-zip/assets/schema/blueprint-schema.json

# a theme without a source that is already on disk (default ships with the core) is used as is;
# --update re-downloads it from omeka.org
if [[ $SECTION_SKIP -eq 0 ]]; then
    printf '{ "themes": ["default"] }' > /tmp/bp-files/theme.blueprint.json
fi
assert_output_contains "blueprint:deploy keeps a theme already on disk" "already present" \
    $CLI blueprint:deploy /tmp/bp-files/theme.blueprint.json --skip core --force
assert_output_contains "blueprint:deploy --update re-downloads it" "downloaded" \
    $CLI blueprint:deploy /tmp/bp-files/theme.blueprint.json --skip core --force --update

# sites: created after users, skipped on a re-run, brought in line with --update; a site without a
# slug is matched by its title, so a re-run never duplicates it
if [[ $SECTION_SKIP -eq 0 ]]; then
    cat > /tmp/bp-files/sites.blueprint.json <<'JSON'
{ "users": [ { "email": "bp-site-editor@example.com", "role": "editor" } ],
  "sites": [
    { "title": "Blueprint Site A", "slug": "bp-site-a", "setAsDefault": true,
      "permissions": [ { "user": "bp-site-editor@example.com", "role": "editor" } ] },
    { "title": "Blueprint Site B", "isPublic": false,
      "permissions": [ { "user": "bp-site-editor@example.com" } ] }
  ] }
JSON
    jq '.sites[1].isPublic = true | .sites[0].permissions[0].role = "admin"' \
        /tmp/bp-files/sites.blueprint.json > /tmp/bp-files/sites-update.blueprint.json
fi
run            "remove a site left by an earlier run"                      $CLI site:delete bp-site-a --ignore-not-found
run            "remove a site left by an earlier run"                      bash -c "$CLI site:list --json | jq -r '.[] | select(.title==\"Blueprint Site B\") | .slug' | xargs -r -n1 $CLI site:delete"

assert_success "blueprint:validate accepts a blueprint with sites"         $CLI blueprint:validate /tmp/bp-files/sites.blueprint.json
assert_success "blueprint:deploy creates the sites"                        $CLI blueprint:deploy /tmp/bp-files/sites.blueprint.json --skip core --force
assert_output_is "site A is the default site" "true"                       bash -c "$CLI site:list --json | jq -r '.[] | select(.slug==\"bp-site-a\") | .is_default'"
assert_output_is "site B is private" "false"                               bash -c "$CLI site:list --json | jq -r '.[] | select(.title==\"Blueprint Site B\") | .is_public'"
assert_output_is "site A granted its permission" "editor"                  bash -c "$CLI site:list-permissions bp-site-a --json | jq -r '.[] | select(.email==\"bp-site-editor@example.com\") | .role'"
assert_output_is "site B (no slug) got its permission with the viewer default" "viewer" \
    bash -c "$CLI site:list-permissions \$($CLI site:list --json | jq -r '.[] | select(.title==\"Blueprint Site B\") | .slug') --json | jq -r '.[] | select(.email==\"bp-site-editor@example.com\") | .role'"
assert_output_contains "a re-run skips the existing sites" "already exists" \
    $CLI blueprint:deploy /tmp/bp-files/sites.blueprint.json --skip core --force
assert_output_is "the re-run did not duplicate the slug-less site" "1"     bash -c "$CLI site:list --json | jq '[.[] | select(.title==\"Blueprint Site B\")] | length'"
assert_success "blueprint:deploy --update reconciles the sites"            $CLI blueprint:deploy /tmp/bp-files/sites-update.blueprint.json --skip core --force --update
assert_output_is "--update made site B public" "true"                      bash -c "$CLI site:list --json | jq -r '.[] | select(.title==\"Blueprint Site B\") | .is_public'"
assert_output_is "--update changed the role" "admin"                       bash -c "$CLI site:list-permissions bp-site-a --json | jq -r '.[] | select(.email==\"bp-site-editor@example.com\") | .role'"

# a blueprint site whose slug is another site's id: the applier must act on the site it matched,
# not on the site with that id
BP_SITE_A_ID=""
if [[ $SECTION_SKIP -eq 0 ]]; then
    BP_SITE_A_ID=$($CLI site:list --json | jq -r '.[] | select(.slug=="bp-site-a") | .id')
    cat > /tmp/bp-files/sites-collide.blueprint.json <<JSON
{ "users": [ { "email": "bp-site-editor@example.com", "role": "editor" } ],
  "sites": [ { "title": "Blueprint Collide", "slug": "$BP_SITE_A_ID",
               "permissions": [ { "user": "bp-site-editor@example.com", "role": "viewer" } ] } ] }
JSON
fi
run            "remove a site left by an earlier run"                      bash -c "$CLI site:list --json | jq -r '.[] | select(.title==\"Blueprint Collide\") | .id' | xargs -r -n1 $CLI site:delete"
assert_success "blueprint:deploy a site whose slug is another site's id"   $CLI blueprint:deploy /tmp/bp-files/sites-collide.blueprint.json --skip core --force
assert_output_is "the permission went to the matched site" "viewer"        bash -c "$CLI site:list --json | jq -r '.[] | select(.title==\"Blueprint Collide\") | .id' | xargs -I{} $CLI site:list-permissions {} --json | jq -r '.[] | select(.email==\"bp-site-editor@example.com\") | .role'"
assert_output_is "the site with that id kept its role" "admin"             bash -c "$CLI site:list-permissions bp-site-a --json | jq -r '.[] | select(.email==\"bp-site-editor@example.com\") | .role'"
run            "delete the colliding site"                                 bash -c "$CLI site:list --json | jq -r '.[] | select(.title==\"Blueprint Collide\") | .id' | xargs -r -n1 $CLI site:delete"

# sites[].assignNewItems (spec v0.2.0): on create, with --update when given, and in the export
if [[ $SECTION_SKIP -eq 0 ]]; then
    mkdir -p /tmp/bp-assign
    printf '{ "sites": [ { "title": "BP No New Items", "slug": "bp-no-new-items", "assignNewItems": false } ] }' > /tmp/bp-assign/off.blueprint.json
    printf '{ "sites": [ { "title": "BP No New Items", "slug": "bp-no-new-items" } ] }' > /tmp/bp-assign/unset.blueprint.json
    printf '{ "sites": [ { "title": "BP No New Items", "slug": "bp-no-new-items", "assignNewItems": true } ] }' > /tmp/bp-assign/on.blueprint.json
fi
run            "delete an assignNewItems site left by an earlier run"        $CLI site:delete bp-no-new-items --ignore-not-found
ASSIGN_SQL="echo \"select assign_new_items from site where slug = 'bp-no-new-items'\" | mysql --raw -u root -proot -h db -N omeka"
assert_success "blueprint:deploy creates a site with assignNewItems: false"  $CLI blueprint:deploy /tmp/bp-assign/off.blueprint.json --skip core --force
assert_output_is "the new site takes no new items" "0"                       bash -c "$ASSIGN_SQL"
assert_output_contains "the export writes assignNewItems: false" '"assignNewItems": false' \
    bash -c "$CLI blueprint:export | grep -v '^//' | jq '.sites[] | select(.slug == \"bp-no-new-items\")'"
assert_success "blueprint:deploy --update without the key"                   $CLI blueprint:deploy /tmp/bp-assign/unset.blueprint.json --skip core --force --update
assert_output_is "without the key the site is left as it is" "0"             bash -c "$ASSIGN_SQL"
assert_success "blueprint:deploy --update with assignNewItems: true"         $CLI blueprint:deploy /tmp/bp-assign/on.blueprint.json --skip core --force --update
assert_output_is "--update starts assigning new items" "1"                   bash -c "$ASSIGN_SQL"
run            "delete the assignNewItems site"                              bash -c "$CLI site:delete bp-no-new-items && rm -rf /tmp/bp-assign"

# export the live instance and check the result round-trips through validate
assert_success "blueprint:export writes a blueprint"                        bash -c "$CLI blueprint:export /tmp/exported.blueprint.jsonc"
run    "make a read-only directory"  bash -c "rm -rf /tmp/osc-readonly && mkdir /tmp/osc-readonly && chmod 0555 /tmp/osc-readonly"
assert_output_contains "blueprint:export to an unwritable file names the reason" "Permission denied"  $CLI blueprint:export /tmp/osc-readonly/x.jsonc
assert_success "the exported blueprint validates"                          $CLI blueprint:validate /tmp/exported.blueprint.jsonc
assert_output_contains "a vocabulary without a known source is listed in the header, to complete" '//   {"prefix":' \
    $CLI blueprint:export
assert_output_contains "the export captures an installed module" "Common"   $CLI blueprint:export
assert_output_contains "the export captures a site" '"slug": "bp-site-a"'  $CLI blueprint:export
# site permissions (and the users they name) are exported only with --include site-permissions
run            "add a user without a site permission"                      $CLI user:add bp-no-site@example.com "No Site" researcher secret123 --ignore-existing
assert_output_is "the default export has no users" "0"                     bash -c "$CLI blueprint:export | grep -v '^//' | jq '.users // [] | length'"
assert_output_is "the default export has no site permissions" "0"          bash -c "$CLI blueprint:export | grep -v '^//' | jq '[.sites[] | select(.permissions)] | length'"
assert_output_contains "--include site-permissions exports the permissions" '"permissions"' \
    $CLI blueprint:export --include site-permissions
assert_output_contains "--include site-permissions declares the users they name" '"email": "bp-site-editor@example.com"' \
    $CLI blueprint:export --include site-permissions
assert_output_is "--include site-permissions skips a user without one" "0" bash -c "$CLI blueprint:export --include site-permissions | grep -c bp-no-site@example.com"
assert_success "an export with site permissions validates"                 bash -c "$CLI blueprint:export /tmp/exported-permissions.blueprint.jsonc --include site-permissions && $CLI blueprint:validate /tmp/exported-permissions.blueprint.jsonc"
run            "remove the user without a site permission"                 $CLI user:delete bp-no-site@example.com
assert_fail    "blueprint:export rejects an unknown --include part"        $CLI blueprint:export --include passwords
assert_output_contains "the export marks the default site" '"setAsDefault": true' $CLI blueprint:export

# bundle: everything a blueprint needs, downloaded into one folder whose blueprint only uses relative
# sources; then deployed with --self-contained, from disk and over HTTP
BUNDLE_SRC=/tmp/bp-bundle-src
BUNDLE=/tmp/bp-bundle
CUSTOMVOCAB_ZIP=https://github.com/omeka-s-modules/CustomVocab/releases/download/v2.1.0/CustomVocab-2.1.0.zip
OMEKA_VERSION=""
if [[ $SECTION_SKIP -eq 0 ]]; then
    rm -rf "$BUNDLE_SRC" "$BUNDLE" "$BUNDLE".partial-* && mkdir -p "$BUNDLE_SRC"
    cp /app/omeka-s-cli/examples/resource-template/base_resource.json "$BUNDLE_SRC/"
    OMEKA_VERSION=$($CLI core:version)
    cat > "$BUNDLE_SRC/site.blueprint.json" <<JSON
{ "preferredVersions": { "omeka": "$OMEKA_VERSION" },
  "modules": [ "Common", { "name": "CustomVocab", "source": "$CUSTOMVOCAB_ZIP" } ],
  "themes": [ "default", "freedom" ],
  "vocabularies": [ { "prefix": "schema", "namespaceUri": "https://schema.org/", "label": "schema.org",
                      "source": "https://schema.org/version/latest/schemaorg-current-https.rdf" } ],
  "resourceTemplates": [ { "source": "./base_resource.json" } ],
  "sites": [ { "title": "Bundle Site", "slug": "bp-bundle-site", "theme": "freedom" } ],
  "settings": { "installation_title": "Bundle Demo" } }
JSON
    cat > "$BUNDLE_SRC/php.blueprint.json" <<'JSON'
{ "files": [ { "source": "php://filter/resource=/etc/hostname", "destination": "files/leak.txt" } ] }
JSON
    cat > "$BUNDLE_SRC/git.blueprint.json" <<JSON
{ "preferredVersions": { "omeka": "$OMEKA_VERSION" },
  "modules": [ { "name": "CustomVocab", "source": "gh:omeka-s-modules/CustomVocab" } ] }
JSON
fi
assert_output_contains "blueprint:validate --self-contained flags repository sources" "has no source" \
    $CLI blueprint:validate "$BUNDLE_SRC/site.blueprint.json" --self-contained
assert_output_contains "blueprint:validate rejects a php:// source" "starts with a URI scheme" \
    $CLI blueprint:validate "$BUNDLE_SRC/php.blueprint.json"
assert_output_contains "blueprint:validate --self-contained flags a git source" "is not a relative path inside the blueprint" \
    $CLI blueprint:validate "$BUNDLE_SRC/git.blueprint.json" --self-contained
assert_output_contains "blueprint:bundle refuses a git source" "can't be bundled" \
    $CLI blueprint:bundle "$BUNDLE_SRC/git.blueprint.json" /tmp/bp-bundle-git
assert_success "a refused git bundle leaves no directory behind"           test ! -e /tmp/bp-bundle-git
assert_success "blueprint:bundle writes a bundle"                          $CLI blueprint:bundle "$BUNDLE_SRC/site.blueprint.json" "$BUNDLE"
assert_success "the bundle holds the core release"                         test -f "$BUNDLE/core/omeka-s-$OMEKA_VERSION.zip"
assert_success "the bundle names the core in install.source"                jq -e ".install.source == \"./core/omeka-s-$OMEKA_VERSION.zip\" and (.\"x-omeka-s-cli\".install.source == null)" "$BUNDLE/blueprint.json"
run            "write a blueprint with the deprecated core source key"      bash -c "jq '.\"x-omeka-s-cli\" = {install: {source: .install.source}} | del(.install.source) | if .install == {} then del(.install) else . end' $BUNDLE/blueprint.json > $BUNDLE/deprecated.blueprint.json"
assert_output_contains "the deprecated core source key still works, with a warning" "x-omeka-s-cli.install.source is deprecated: use install.source." \
    $CLI blueprint:validate "$BUNDLE/deprecated.blueprint.json" --self-contained
run            "remove the deprecated-key blueprint"                        rm -f "$BUNDLE/deprecated.blueprint.json"
assert_output_is "the ZIP module became a local zip" "true"                bash -c "jq -r '.modules[1].source | startswith(\"./modules/CustomVocab-\")' $BUNDLE/blueprint.json"
assert_success "the bundled module ZIP is the release, unchanged" \
    bash -c "curl -fsSL -o /tmp/bp-customvocab.zip $CUSTOMVOCAB_ZIP && cmp /tmp/bp-customvocab.zip $BUNDLE/modules/CustomVocab-2.1.0.zip; rc=\$?; rm -f /tmp/bp-customvocab.zip; exit \$rc"
assert_output_is "the repository theme keeps its folder name" "freedom"       jq -r '.themes[1].name' "$BUNDLE/blueprint.json"
assert_output_is "every source in the bundle is relative" "0" \
    bash -c "jq '[.. | objects | .source? // empty | select(startswith(\"./\") | not)] | length' $BUNDLE/blueprint.json"
assert_success "blueprint:validate --self-contained accepts the bundle"    $CLI blueprint:validate "$BUNDLE/blueprint.json" --self-contained
assert_fail    "blueprint:bundle refuses a non-empty output directory"     $CLI blueprint:bundle "$BUNDLE_SRC/site.blueprint.json" "$BUNDLE"
assert_success "a refused bundle leaves no partial directory behind"       bash -c "! compgen -G '$BUNDLE.partial-*' > /dev/null"
run            "remove a re-bundle left by an earlier run"                 rm -rf /tmp/bp-rebundle
assert_success "blueprint:bundle into . re-bundles a bundle (no network needed)" \
    bash -c "mkdir -p /tmp/bp-rebundle && cd /tmp/bp-rebundle && $CLI blueprint:bundle $BUNDLE/blueprint.json ."
assert_success "the re-bundle is the same blueprint"                       bash -c "diff <(jq -S . $BUNDLE/blueprint.json) <(jq -S . /tmp/bp-rebundle/blueprint.json)"
assert_fail    "blueprint:bundle --force refuses to replace the directory holding the blueprint" \
    bash -c "cd $BUNDLE && $CLI blueprint:bundle blueprint.json . --force"
assert_success "the refused --force left the bundle intact"                test -f "$BUNDLE/blueprint.json"
run            "remove the re-bundle"                                      rm -rf /tmp/bp-rebundle
assert_output_contains "a dry run takes the core from the bundle" "from omeka-s-$OMEKA_VERSION.zip" \
    $CLI blueprint:deploy "$BUNDLE/blueprint.json" --self-contained --dry-run
run            "remove a site left by an earlier run"                      $CLI site:delete bp-bundle-site --ignore-not-found
run            "remove the theme, so the deploy must take it from the bundle" $CLI theme:delete freedom --force
assert_success "blueprint:deploy --self-contained deploys the bundle"      $CLI blueprint:deploy "$BUNDLE/blueprint.json" --skip core --force --self-contained
assert_success "the theme came from the bundle"                            test -f /var/www/omeka-s/themes/freedom/config/theme.ini
assert_output_is "the site uses the bundled theme" "freedom" \
    bash -c "$CLI site:list --json | jq -r '.[] | select(.slug==\"bp-bundle-site\") | .theme'"

# the same bundle served over HTTP: relative sources resolve against the blueprint URL, and a
# reference leaving that URL is rejected (a remote blueprint's folder is its root)
BUNDLE_SERVER=""
if [[ $SECTION_SKIP -eq 0 ]]; then
    mkdir -p "$BUNDLE/sub"
    printf '{ "files": [ { "source": "../core/omeka-s-%s.zip", "destination": "files/x.zip" } ] }' "$OMEKA_VERSION" \
        > "$BUNDLE/sub/escape.blueprint.json"
    php -S 127.0.0.1:8765 -t "$BUNDLE" > /dev/null 2>&1 &
    BUNDLE_SERVER=$!
    sleep 1
fi
assert_success "blueprint:validate --self-contained accepts a bundle over HTTP" \
    $CLI blueprint:validate http://127.0.0.1:8765/blueprint.json --self-contained
assert_output_contains "a reference leaving the bundle URL is rejected" "outside the root" \
    $CLI blueprint:validate http://127.0.0.1:8765/sub/escape.blueprint.json --self-contained
assert_output_contains "a reference leaving the bundle URL is rejected without --self-contained too" "outside the root" \
    $CLI blueprint:validate http://127.0.0.1:8765/sub/escape.blueprint.json
assert_success "blueprint:deploy --self-contained deploys a bundle over HTTP" \
    $CLI blueprint:deploy http://127.0.0.1:8765/blueprint.json --skip core --force --self-contained
if [[ -n "$BUNDLE_SERVER" ]]; then kill "$BUNDLE_SERVER" 2>/dev/null || true; rm -rf "$BUNDLE/sub"; fi

# the core and theme commands the bundle relies on
run            "remove a core download left by an earlier run"             rm -rf /tmp/core-from-zip
assert_success "core:download --source installs from a local release zip" \
    $CLI core:download /tmp/core-from-zip --source "$BUNDLE/core/omeka-s-$OMEKA_VERSION.zip" --create-destination
assert_success "the core files are there"                                  test -f /tmp/core-from-zip/application/Module.php
assert_output_is "the created destination has mode 755" "drwxr-xr-x"      stat -c %A /tmp/core-from-zip
BUNDLED_THEME=""
if [[ $SECTION_SKIP -eq 0 ]]; then BUNDLED_THEME=$(ls "$BUNDLE"/themes/freedom-*.zip); fi
run            "remove a theme left by an earlier run"                     $CLI theme:delete bundle-theme --force --ignore-not-found
assert_success "theme:download --dir installs a zip into that folder"      $CLI theme:download "$BUNDLED_THEME" --dir bundle-theme
assert_success "the theme is in that folder"                               test -f /var/www/omeka-s/themes/bundle-theme/config/theme.ini
assert_fail    "theme:download --dir rejects a path"                       $CLI theme:download "$BUNDLED_THEME" --dir ../escape --force
run            "remove the --dir theme"                                    $CLI theme:delete bundle-theme --force

# download: the bundle's core, modules and themes put on disk without a database (e.g. to build an
# image), from outside any Omeka S directory
DOWNLOAD=/tmp/bp-download
run            "remove a download left by an earlier run"                  rm -rf "$DOWNLOAD"
assert_success "blueprint:download puts the core and add-ons on disk" \
    bash -c "cd /tmp && $CLI blueprint:download $BUNDLE/blueprint.json --self-contained --base-path $DOWNLOAD"
assert_output_is "the core is the bundled release" "$OMEKA_VERSION" \
    bash -c "grep -oP \"const VERSION = '\K[^']+\" $DOWNLOAD/application/Module.php"
assert_success "the modules are there"                                     test -f "$DOWNLOAD/modules/Common/config/module.ini" -a -f "$DOWNLOAD/modules/CustomVocab/config/module.ini"
assert_success "the theme is there"                                        test -f "$DOWNLOAD/themes/freedom/config/theme.ini"
assert_fail    "database.ini was not written"                              grep -Eq '^\s*(user|dbname)\s*=\s*"?[^"[:space:]]' "$DOWNLOAD/config/database.ini"
assert_output_contains "a second run keeps what is there" "already present" \
    bash -c "cd /tmp && $CLI blueprint:download $BUNDLE/blueprint.json --self-contained --base-path $DOWNLOAD"
assert_output_contains "--skip core --update downloads the add-ons into the core again" "CustomVocab' v2.1.0 downloaded" \
    bash -c "cd /tmp && $CLI blueprint:download $BUNDLE/blueprint.json --self-contained --base-path $DOWNLOAD --skip core,themes --update -v"
assert_output_contains "blueprint:download rejects an unknown phase" "Unknown phase" \
    $CLI blueprint:download "$BUNDLE/blueprint.json" --base-path "$DOWNLOAD" --skip settings
assert_output_contains "the core phase needs --base-path" "needs --base-path" \
    bash -c "cd /tmp && $CLI blueprint:download $BUNDLE/blueprint.json"
run            "remove the download"                                       rm -rf "$DOWNLOAD"

# a full deploy (core phase included) started outside the Omeka S directory: it, and the processes
# it continues in after the core install, must find the instance through --base-path alone, not by
# searching the working directory. Resets the instance (database.ini is reused), so keep this last.
assert_success "blueprint:deploy with the core phase works outside the Omeka S directory" \
    bash -c "cd /tmp && set -o pipefail && $CLI blueprint:deploy $BP ${BP_ROOT[*]} --base-path /var/www/omeka-s --force 2>&1 | tee /tmp/bp-reset.log"
assert_success "the --force reset says it is deprecated"                    grep -q "is deprecated and will be removed in 2.0" /tmp/bp-reset.log
assert_output_is "the deploy from outside the Omeka S directory applied its settings" '"Blueprint Demo"' \
    bash -c "cd /tmp && $CLI config:get installation_title --base-path /var/www/omeka-s"
# no --admin-* flags were passed, so the administrator comes from the blueprint's install.admin
assert_output_contains "the core install took its admin from install.admin" "Blueprint Admin" \
    bash -c "cd /tmp && $CLI user:list --base-path /var/www/omeka-s"

# ── summary ──────────────────────────────────────────────────────────────────

summary
