# Examples for docs/extensions.md. Run by tests/docs-examples.sh on an installed Omeka S; the regions
# between the --8<-- markers are shown on the page.

# the example module of the page, in modules/ and installed (a module's commands appear while it is active)
cp -r "$REPO_DIR/docs/examples/files/extensions/Greeting" modules/
omeka-s-cli module:install Greeting --quiet

# --8<-- [start:run]
omeka-s-cli greeting:hello Ada
# --8<-- [end:run]
omeka-s-cli greeting:hello Ada 2>/dev/null | grep 'Hello, Ada!' > /dev/null

# --8<-- [start:json]
omeka-s-cli greeting:hello Ada --json
# --8<-- [end:json]
omeka-s-cli greeting:hello Ada --json 2>/dev/null | jq -e '.[0].greeting == "Hello, Ada!"'

# the message is on stderr, so it never mixes with the data
omeka-s-cli greeting:hello Ada --json 2>&1 >/dev/null | grep 'Greeting Ada' > /dev/null

# the command list shows the command
omeka-s-cli | grep 'greeting:hello' > /dev/null

# --8<-- [start:user]
omeka-s-cli greeting:user admin@example.org
omeka-s-cli greeting:user nobody@example.org --ignore-not-found
# --8<-- [end:user]
omeka-s-cli greeting:user admin@example.org 2>/dev/null | grep 'Hello, ' > /dev/null
omeka-s-cli greeting:user 1 --json 2>/dev/null | jq -e '.[0].greeting | startswith("Hello, ")'
! omeka-s-cli greeting:user nobody@example.org 2> "$SCRATCH_DIR/not-found.txt" || exit 1
grep "User 'nobody@example.org' was not found." "$SCRATCH_DIR/not-found.txt" > /dev/null
omeka-s-cli greeting:user nobody@example.org --ignore-not-found 2>&1 | grep 'Nothing to do.' > /dev/null

# --8<-- [start:skip]
omeka-s-cli --skip-extensions
# --8<-- [end:skip]
! omeka-s-cli --skip-extensions | grep 'greeting:hello' > /dev/null || exit 1
! omeka-s-cli greeting:hello Ada --skip-extensions || exit 1
