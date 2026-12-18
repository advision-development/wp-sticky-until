#!/bin/sh
# Lint every PHP file on the oldest and newest PHP the plugin supports (needs Docker).
set -e
cd "$(dirname "$0")/.."
for v in 7.4 8.4; do
	docker run --rm -q -v "$PWD:/app:ro" -w /app "php:$v-cli" sh -c \
		'find . -name "*.php" -not -path "./dev/*" -not -path "*/node_modules/*" -print0 | xargs -0 -n1 php -l >/dev/null' \
		&& echo "PHP $v: lint clean"
done
