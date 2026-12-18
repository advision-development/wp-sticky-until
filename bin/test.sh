#!/bin/sh
# Start the dev WordPress, install it, and run the integration tests (needs Docker).
set -e
cd "$(dirname "$0")/.."
docker compose -f dev/docker-compose.yml up -d --quiet-pull
dev/setup.sh
docker compose -f dev/docker-compose.yml run --rm -T cli wp eval-file wp-content/plugins/sticky-until/tests/run.php
