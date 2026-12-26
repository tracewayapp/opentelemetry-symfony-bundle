#!/usr/bin/env bash
# Runs the application against collectors that fail and with a broken SDK configuration. Needs no Docker.
set -euo pipefail
cd "$(dirname "$0")"

if [ ! -d vendor ]; then
    composer install --no-interaction --quiet
fi

rm -rf var/cache
php failures.php
