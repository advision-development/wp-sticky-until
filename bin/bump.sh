#!/bin/sh
# Set a new version everywhere it lives: bin/bump.sh 0.3.0
# Then fill in its CHANGELOG.md section, commit, and tag (see README, "Releasing").
set -e
cd "$(dirname "$0")/.."
new="$1"
echo "$new" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+$' || { echo "usage: bin/bump.sh X.Y.Z" >&2; exit 1; }
old=$(sed -n 's/^ \* Version: *//p' sticky-until.php)
sed -i.bak -e "s/^\( \* Version: *\)$old\$/\1$new/" -e "s/'STICKY_UNTIL_VERSION', '$old'/'STICKY_UNTIL_VERSION', '$new'/" sticky-until.php
rm sticky-until.php.bak
grep -q "^## $new" CHANGELOG.md || {
	awk -v v="$new" -v d="$(date +%Y-%m-%d)" 'NR==1{print; print ""; print "## " v " (" d ")"; print ""; print "- "; next} {print}' CHANGELOG.md > CHANGELOG.md.tmp
	mv CHANGELOG.md.tmp CHANGELOG.md
}
echo "$old -> $new. Now write the CHANGELOG.md entry."
