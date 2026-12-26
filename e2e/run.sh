#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"

mkdir -p output var
rm -f output/traces.jsonl
chmod 777 output || true

docker compose up -d
trap 'docker compose down -v >/dev/null 2>&1 || true' EXIT

echo "Waiting for collector on :4318 ..."
for _ in $(seq 1 30); do
    if curl -s -o /dev/null http://127.0.0.1:4318; then
        break
    fi
    sleep 1
done

if [ ! -d vendor ]; then
    composer install --no-interaction --quiet
fi

rm -rf var/cache
php scenario.php

probes=()
for protocol in http/json http/protobuf; do
    trace_id=$(OTEL_EXPORTER_OTLP_TRACES_PROTOCOL="$protocol" \
        OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=http://127.0.0.1:4318/v1/traces \
        php scenario.php --probe "$protocol")
    probes+=("$trace_id")
done

# Flush the file exporter before comparing the CLI output with the received spans.
docker compose stop otel-collector
php assert.php "${probes[@]}"
