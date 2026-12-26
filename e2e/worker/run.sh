#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
[ -f ../conformance/vendor/autoload.php ] || composer -d ../conformance install --no-interaction --no-dev --optimize-autoloader
export COMPOSE_PROFILES=test
export COMPOSE_PROJECT_NAME="traceway-worker-$$"
WORKER_OUTPUT=$(mktemp -d)
TRACEWAY_TEST_TOKEN=$(php -r 'echo bin2hex(random_bytes(32));')
export WORKER_OUTPUT TRACEWAY_TEST_TOKEN
export COLLECTOR_USER="$(id -u):$(id -g)"
trap 'docker compose down -v; rm -rf "$WORKER_OUTPUT"' EXIT
docker compose up -d
python3 check.py || { docker compose logs --tail 25; exit 1; }
