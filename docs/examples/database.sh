# Examples for docs/commands/database.md. Run by tests/docs-examples.sh on a freshly installed instance.

items() { mysql -u root -p"$DB_ROOT_PASSWORD" -h "$DB_HOST" -N "$1" -e 'SELECT COUNT(*) FROM item'; }
omeka-s-cli item:import "$REPO_DIR/examples/items/item-no-id.jsonld" --quiet
ITEMS=$(items "$DB_NAME")
test "$ITEMS" -ge 1
mkdir -p ~/backups
rm -f ~/backups/omeka-"$(date +%F)".sql.gz ~/omeka-transfer.sql.gz

# --8<-- [start:export]
omeka-s-cli db:export ~/backups/omeka-"$(date +%F)".sql.gz
# --8<-- [end:export]
gzip -t ~/backups/omeka-"$(date +%F)".sql.gz
test "$(stat -c %a ~/backups/omeka-"$(date +%F)".sql.gz)" = 600

# --8<-- [start:exclude-data]
omeka-s-cli db:export ~/backups/omeka-small.sql.gz --exclude-data job --force
# --8<-- [end:exclude-data]
grep -q '^CREATE TABLE `job`' <(zcat ~/backups/omeka-small.sql.gz)
! grep -q '^INSERT INTO `job`' <(zcat ~/backups/omeka-small.sql.gz) || exit 1

# an item added after the backup is gone after the restore
omeka-s-cli item:import "$REPO_DIR/tests/fixtures/items/item-sql-title.jsonld" --quiet
test "$(items "$DB_NAME")" -gt "$ITEMS"

# --8<-- [start:restore]
omeka-s-cli db:import --force ~/backups/omeka-"$(date +%F)".sql.gz
# --8<-- [end:restore]
test "$(items "$DB_NAME")" = "$ITEMS"

# "the new server": a second instance on the same code, with a database of another name
NEW_DIR=~/omeka-s-new
NEW_DB="${DB_NAME}_new"
mysql -u root -p"$DB_ROOT_PASSWORD" -h "$DB_HOST" -e "DROP DATABASE IF EXISTS \`$NEW_DB\`; CREATE DATABASE \`$NEW_DB\`;
    GRANT ALL ON \`$NEW_DB\`.* TO '$DB_USER'@'%';"
rm -rf "$NEW_DIR" && mkdir -p "$NEW_DIR/config"
for entry in "$PWD"/* "$PWD"/.[!.]*; do
    [[ -e "$entry" && "$(basename "$entry")" != config ]] && ln -s "$entry" "$NEW_DIR/"
done
for file in config/*; do
    [[ "$(basename "$file")" != database.ini ]] && cp -r "$file" "$NEW_DIR/config/"
done
omeka-s-cli --base-path "$NEW_DIR" config:create-db-ini --host "$DB_HOST" --dbname "$NEW_DB" \
    --username "$DB_USER" --password "$DB_PASSWORD" --quiet

# --8<-- [start:copy]
# on the old server
omeka-s-cli db:export ~/omeka-transfer.sql.gz
# on the new server, once the file is there
cd ~/omeka-s-new
omeka-s-cli db:import --force ~/omeka-transfer.sql.gz
# --8<-- [end:copy]
test "$(items "$NEW_DB")" = "$ITEMS"
cd "$OLDPWD"

mysql -u root -p"$DB_ROOT_PASSWORD" -h "$DB_HOST" "$NEW_DB" -e 'CREATE TABLE osc_marker (id int)'
# --8<-- [start:copy-pipe]
omeka-s-cli db:export --gzip - | omeka-s-cli --base-path ~/omeka-s-new db:import - --force
# --8<-- [end:copy-pipe]
test "$(items "$NEW_DB")" = "$ITEMS"
test "$(mysql -u root -p"$DB_ROOT_PASSWORD" -h "$DB_HOST" -N "$NEW_DB" -e "SHOW TABLES LIKE 'osc_marker'")" = ""

# --8<-- [start:clear]
omeka-s-cli db:clear --force
# --8<-- [end:clear]
test "$(mysql -u root -p"$DB_ROOT_PASSWORD" -h "$DB_HOST" -N "$DB_NAME" -e 'SHOW TABLES' | wc -l)" = 0
rc=0; omeka-s-cli core:status --is-installed || rc=$?
test "$rc" = 1
