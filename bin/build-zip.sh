#!/bin/sh
# Build dist/sticky-until-<version>.zip (a sticky-until/ folder with only what a site needs)
# and dist/sticky-until-<version>.zip.sha256. The release workflow runs this; so can you.
set -e
export TZ=UTC
cd "$(dirname "$0")/.."
version=$(sed -n 's/^ \* Version: *//p' sticky-until.php)
name="sticky-until-$version.zip"
stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT
mkdir -p dist "$stage/sticky-until"
cp -R sticky-until.php uninstall.php README.md CHANGELOG.md includes assets "$stage/sticky-until/"
rm -f "dist/$name" "dist/$name.sha256"
# Fixed timestamps and order, so the same commit always builds the same zip.
find "$stage/sticky-until" -exec touch -t 202001010000 {} +
(cd "$stage" && find sticky-until -type f | LC_ALL=C sort | zip -qX "$OLDPWD/dist/$name" -@)
(cd dist && { command -v sha256sum >/dev/null && sha256sum "$name" || shasum -a 256 "$name"; } > "$name.sha256")
echo "dist/$name"
cat "dist/$name.sha256"
