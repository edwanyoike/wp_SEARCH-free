#!/usr/bin/env bash
# Build the local staging folder for an ozulabs-turbo-search-for-woocommerce WordPress.org SVN
# release, from the plugin's already-built dist zip. Read SVN_RELEASE.md before using this — this
# script only prepares files locally; it never touches SVN itself (no svn binary call, no
# credentials). See SVN_RELEASE.md for the commands to run afterward.
#
# Usage: hooks/prepare-svn-release.sh
# Requires dist/ozulabs-turbo-search-for-woocommerce-X.Y.Z.zip to already exist (run ./build.sh
# first — it commits and builds the zip in one step).

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIST="$ROOT/dist"
PLUGIN_SLUG="ozulabs-turbo-search-for-woocommerce"

VERSION=$(grep -m1 '^ \* Version:' "$ROOT/turbo-search-for-woocommerce.php" | sed 's/.*Version:[[:space:]]*//' | tr -d $'\r ')
ZIP="$DIST/${PLUGIN_SLUG}-${VERSION}.zip"

if [ ! -f "$ZIP" ]; then
    echo "error: $ZIP not found. Run ./build.sh first." >&2
    exit 1
fi

STAGE="$DIST/svn-release-staging"
rm -rf "$STAGE"
mkdir -p "$STAGE/trunk" "$STAGE/assets"

UNZIP_TMP=$(mktemp -d)
trap 'rm -rf "$UNZIP_TMP"' EXIT
unzip -q "$ZIP" -d "$UNZIP_TMP"
mv "$UNZIP_TMP/${PLUGIN_SLUG}"/* "$STAGE/trunk"/

# Unlike ozupay-free, this repo keeps its WordPress.org marketing assets
# (banner/icon/screenshot) loose at the repo root, not under a dedicated
# assets/ subfolder — that name is already taken here by the plugin's own
# runtime assets/ (js/css/images shipped inside trunk).
cp "$ROOT"/banner-*.png "$ROOT"/icon-*.png "$STAGE/assets"/ 2>/dev/null || true
cp "$ROOT"/screenshot-*.png "$STAGE/assets"/ 2>/dev/null || true

STABLE_TAG=$(grep -m1 '^Stable tag:' "$STAGE/trunk/readme.txt" | sed 's/Stable tag:[[:space:]]*//')
PLUGIN_VERSION=$(grep -m1 '^ \* Version:' "$STAGE/trunk/turbo-search-for-woocommerce.php" | sed 's/.*Version:[[:space:]]*//' | tr -d $'\r ')

echo "Staged at: $STAGE"
echo "  trunk/  - $(ls "$STAGE/trunk" | wc -l) top-level entries, main file at trunk root: $( [ -f "$STAGE/trunk/turbo-search-for-woocommerce.php" ] && echo yes || echo NO-MISSING )"
echo "  assets/ - $(ls "$STAGE/assets" | tr '\n' ' ')"
echo "  Stable tag (readme.txt): $STABLE_TAG"
echo "  Version (plugin header): $PLUGIN_VERSION"
if [ "$STABLE_TAG" != "$PLUGIN_VERSION" ]; then
    echo "  MISMATCH — do not release until these agree." >&2
    exit 1
fi
echo ""
echo "Next: follow SVN_RELEASE.md's command sequence, using STAGE=$STAGE"
