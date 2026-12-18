#!/bin/sh
# Make sticky-until-<version>.zip, holding a sticky-until/ folder with only what a site needs.
set -e
cd "$(dirname "$0")/.."
version=$(sed -n 's/^ \* Version: *//p' sticky-until.php)
out="sticky-until-$version.zip"
stage=$(mktemp -d)
mkdir "$stage/sticky-until"
cp -R sticky-until.php uninstall.php README.md includes assets "$stage/sticky-until/"
rm -f "$out"
(cd "$stage" && zip -qr - sticky-until) > "$out"
rm -rf "$stage"
echo "$out"
unzip -l "$out" | tail -n +4 | sed '$d' | sed '$d'
