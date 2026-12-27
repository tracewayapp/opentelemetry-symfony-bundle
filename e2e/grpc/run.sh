#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."

work=$(mktemp -d)
image="traceway-grpc-test:$(basename "$work")"
collector=""
cleanup() {
    if [[ -n "$collector" ]]; then
        docker logs --tail 25 "$collector" >&2 || true
        docker rm -f "$collector" >/dev/null 2>&1 || true
    fi
    docker image rm "$image" >/dev/null 2>&1 || true
    rm -rf "$work"
}
trap cleanup EXIT
trap 'exit 1' INT TERM

docker build --quiet --file e2e/grpc/Dockerfile --tag "$image" .
mkdir "$work/output"
limits=(--read-only --cap-drop ALL --security-opt no-new-privileges --cpus 1 --memory 256m --pids-limit 96)
owner="$(id -u):$(id -g)"

# The application shares only the Collector's loopback network. No host ports are published.
collector=$(docker run -d "${limits[@]}" --network none --user "$owner" \
    -e GOMEMLIMIT=160MiB -e GOMAXPROCS=2 \
    -v "$PWD/e2e/grpc/collector.yaml:/etc/otelcol/config.yaml:ro" \
    -v "$work/output:/output" \
    otel/opentelemetry-collector-contrib:0.116.1 --config=/etc/otelcol/config.yaml)
app=(docker run --rm "${limits[@]}" --tmpfs /tmp:size=32m,nosuid,nodev,noexec --network "container:$collector" "$image" scenario.php)

if ! "${app[@]}" 2>"$work/connected.log" || grep -Fq 'Export failure' "$work/connected.log"; then
    echo 'The connected scenario failed.' >&2
    cat "$work/connected.log" >&2
    exit 1
fi
if ! "${app[@]}" refused 2>"$work/refused.log"; then
    cat "$work/refused.log" >&2
    exit 1
fi
if ! grep -Fq 'Export failure' "$work/refused.log"; then
    echo 'Expected an SDK export failure when the receiver refused the connection.' >&2
    cat "$work/refused.log" >&2
    exit 1
fi

# Stop cleanly so the file exporter has flushed all three pipelines.
docker stop --time 10 "$collector" >/dev/null
if [[ "$(docker inspect --format '{{.State.ExitCode}}' "$collector")" != 0 ]]; then
    echo 'The Collector failed to shut down cleanly.' >&2
    exit 1
fi
docker rm "$collector" >/dev/null
collector=""
docker run --rm "${limits[@]}" --network none --user "$owner" -v "$work/output:/output:ro" "$image" assert.php
