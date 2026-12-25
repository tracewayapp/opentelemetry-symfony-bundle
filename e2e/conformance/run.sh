#!/usr/bin/env bash
# Checks what the bundle emits against the semantic conventions with OpenTelemetry's own checker, Weaver.
set -euo pipefail
cd "$(dirname "$0")"

SEMCONV_VERSION="${SEMCONV_VERSION:-v1.46.0}"
WEAVER_VERSION="${WEAVER_VERSION:-v0.30.0}"
REGISTRY="${REGISTRY:-https://github.com/open-telemetry/semantic-conventions/archive/refs/tags/${SEMCONV_VERSION}.zip[model]}"
CONTAINER=traceway-conformance

mkdir -p output
[ -d vendor ] || composer install --no-interaction --quiet

docker rm -f "$CONTAINER" >/dev/null 2>&1 || true
trap 'docker rm -f "$CONTAINER" >/dev/null 2>&1 || true' EXIT
docker run -d --name "$CONTAINER" -v "$PWD/weaver.toml:/conformance/weaver.toml:ro" ${REGISTRY_MOUNT:+-v "$REGISTRY_MOUNT"} \
    -p 127.0.0.1:28318:4318 -p 127.0.0.1:28320:4320 "otel/weaver:${WEAVER_VERSION}" \
    registry live-check -r "$REGISTRY" --v2 --search-all-attributes --config /conformance/weaver.toml \
    --otlp-grpc-address 0.0.0.0 --format json --output http >/dev/null

echo "Waiting for Weaver to load semantic conventions ${SEMCONV_VERSION} ..."
for _ in $(seq 1 90); do
    if curl -sf -m 2 -o /dev/null http://127.0.0.1:28320/health; then
        ready=1
        break
    fi
    sleep 1
done
[ -n "${ready:-}" ] || { docker logs "$CONTAINER" 2>&1 | tail -20; exit 1; }

rm -rf var/cache
php scenario.php http://127.0.0.1:28318

curl -sf -m 30 -X POST http://127.0.0.1:28320/stop >/dev/null
curl -sf -m 60 -o output/report.json http://127.0.0.1:28320/report
php check.php output/report.json
