#!/usr/bin/env bash
#
# Run Koda Init without installing it.
#
# Downloads koda.phar from the GitHub releases into a temporary directory,
# runs it with the arguments you pass, and deletes it afterwards.
#
#   curl -fsSL https://raw.githubusercontent.com/SoltDown99/kodainit/master/koda.sh | bash -s -- init crm
#   bash <(curl -fsSL https://raw.githubusercontent.com/SoltDown99/kodainit/master/koda.sh) init crm -i
#
# Environment variables:
#   KODA_VERSION   Release tag to use (e.g. v0.2.0). Default: latest.
#   KODA_PHAR_URL  Full URL of the PHAR to download (overrides KODA_VERSION).

set -euo pipefail

REPOSITORY="SoltDown99/kodainit"
VERSION="${KODA_VERSION:-latest}"

if [ -n "${KODA_PHAR_URL:-}" ]; then
    PHAR_URL="$KODA_PHAR_URL"
elif [ "$VERSION" = "latest" ]; then
    PHAR_URL="https://github.com/${REPOSITORY}/releases/latest/download/koda.phar"
else
    PHAR_URL="https://github.com/${REPOSITORY}/releases/download/${VERSION}/koda.phar"
fi

fail() {
    printf 'koda: %s\n' "$1" >&2
    exit 1
}

command -v php >/dev/null 2>&1 \
    || fail "PHP is not installed. Koda Init requires PHP 8.4 or newer."

php -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);' \
    || fail "PHP 8.4 or newer is required (found $(php -r 'echo PHP_VERSION;'))."

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/koda-init.XXXXXX")"
trap 'rm -rf "$TMP_DIR"' EXIT

PHAR="$TMP_DIR/koda.phar"

if command -v curl >/dev/null 2>&1; then
    curl -fsSL "$PHAR_URL" -o "$PHAR" || fail "Could not download $PHAR_URL"
elif command -v wget >/dev/null 2>&1; then
    wget -q "$PHAR_URL" -O "$PHAR" || fail "Could not download $PHAR_URL"
else
    fail "curl or wget is required to download Koda Init."
fi

status=0

# With "curl ... | bash", this script's stdin is the pipe it was read from,
# not the keyboard. Give PHP the terminal so interactive prompts (-i) work.
if [ ! -t 0 ] && (: </dev/tty) 2>/dev/null; then
    php "$PHAR" "$@" </dev/tty || status=$?
else
    php "$PHAR" "$@" || status=$?
fi

exit "$status"
