#!/usr/bin/env bash
#
# Builds the shippable plugin tree and ZIP from plugin/ and client/.
#
# The plugin and the screen's scripts built from client/ are copied to a
# temporary staging directory, the autoload manifest is checked there, and
# the result lands in build/. The source tree is never rewritten.
#
# Usage: bin/build.sh
#
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PLUGIN_SRC="$REPO_ROOT/plugin"
BUILD_DIR="$REPO_ROOT/build"
CLIENT_DIR="$REPO_ROOT/client"
SLUG="wpcom-migration"

for command_name in php composer rsync zip node npm; do
    if ! command -v "$command_name" >/dev/null 2>&1; then
        echo "Error: $command_name not found in PATH." >&2
        exit 1
    fi
done

composer install \
    --no-dev \
    --prefer-dist \
    --no-interaction \
    --no-progress \
    --working-dir="$PLUGIN_SRC"

# Build the screen's scripts and their registration PHP into client/build/.
# client/.npmrc makes npm refuse a Node older than the engines field.
# --ignore-scripts: the build needs no install scripts, so no package gets
# to run code here.
if ! npm ci --prefix "$CLIENT_DIR" --ignore-scripts --no-audit --no-fund; then
    echo "Error: installing client/'s packages failed. The build needs Node $(node -p 'require(process.argv[1]).engines.node' "$CLIENT_DIR/package.json"); this is $(node --version)." >&2
    exit 1
fi
npm run --prefix "$CLIENT_DIR" build

STAGING="$(mktemp -d "${TMPDIR:-/tmp}/wpcom-migration-build.XXXXXX")"
trap 'rm -rf "$STAGING"' EXIT

# Composer manifests describe the source; the ZIP carries only vendor/.
rsync -a \
    --exclude '/composer.json' \
    --exclude '/composer.lock' \
    --exclude '.DS_Store' \
    "$PLUGIN_SRC/" "$STAGING/$SLUG/"

# No source maps. The unminified index.js ships too: `wp i18n make-pot`
# skips *.min.js.
rsync -a \
    --exclude '*.map' \
    "$CLIENT_DIR/build/" "$STAGING/$SLUG/build/"

php "$REPO_ROOT/bin/check-autoload-manifest.php" "$STAGING/$SLUG"

rm -rf "$BUILD_DIR/$SLUG" "$BUILD_DIR/$SLUG.zip"
mkdir -p "$BUILD_DIR"
cp -R "$STAGING/$SLUG" "$BUILD_DIR/$SLUG"

# A top-level wpcom-migration/ folder, matching the wp.org slug.
(
    cd "$BUILD_DIR"
    zip -qr "$SLUG.zip" "$SLUG"
)

echo "Built $BUILD_DIR/$SLUG/ and $BUILD_DIR/$SLUG.zip"
