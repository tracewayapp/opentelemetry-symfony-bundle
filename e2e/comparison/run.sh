#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."

with_auto=${WITH_AUTO:-1}
if [[ "$with_auto" != 0 && "$with_auto" != 1 ]]; then
    echo "Use WITH_AUTO=1 to install ext-opentelemetry or 0 for the two bundles only." >&2
    exit 2
fi

tag="traceway-comparison-$$-$RANDOM"
cleanup() {
    docker rm -f "$tag" >/dev/null 2>&1 || true
    docker image rm "$tag" >/dev/null 2>&1 || true
}
trap cleanup EXIT
trap 'exit 1' INT TERM

docker build --quiet --file e2e/comparison/Dockerfile --tag "$tag" --build-arg "WITH_AUTO=$with_auto" . >&2
docker run --rm --name "$tag" --network none --read-only --cap-drop ALL --security-opt no-new-privileges \
    --cpus 1 --memory 384m --pids-limit 64 --tmpfs /tmp:size=64m,nosuid,nodev,noexec \
    "$tag" "${REQUESTS:-2000}" "${ROUNDS:-4}" "${FORMAT:-text}"
