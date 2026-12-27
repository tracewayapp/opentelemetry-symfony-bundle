#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
if [[ ! -f vendor/bin/phpunit ]]; then
    echo 'Run composer install with development dependencies at the project root first.' >&2
    exit 1
fi

scratch=$(mktemp -d)
nodes=""
cleanup() {
    if [[ -n "$nodes" ]]; then
        docker rm -f "$nodes" >/dev/null 2>&1 || true
    fi
    rm -rf "$scratch"
}
trap cleanup EXIT
trap 'exit 1' INT TERM

limits=(--read-only --cap-drop ALL --security-opt no-new-privileges --cpus 2 --pids-limit 128)
php_image=php:8.4-cli
curl -fsSL --retry 2 https://pecl.php.net/get/redis-6.4.0.tgz -o "$scratch/redis.tgz"
curl -fsSL --retry 2 https://pecl.php.net/get/opentelemetry-1.5.0.tgz -o "$scratch/opentelemetry.tgz"
docker run --rm "${limits[@]}" --network none --memory 1g --tmpfs /tmp:exec,size=512m \
    -v "$scratch:/build" --user "$(id -u):$(id -g)" -w /build "$php_image" sh -ec '
    echo "d57629a0f312a0b5e6ff7c8b68c57774c743904682ee0e7ac13a2f050cd1a97a  redis.tgz" | sha256sum -c -
    echo "796676e071b2c6502c4dbdacccd1a2b29e12bf81d5d514b7ba85ce37de232073  opentelemetry.tgz" | sha256sum -c -
    cd /tmp
    for component in redis-6.4.0 opentelemetry-1.5.0; do
        extension=${component%-*}
        tar -xzf "/build/$extension.tgz"
        (
            cd "$component"
            phpize >/dev/null
            ./configure >/dev/null
            make -j2 >/dev/null
            cp "modules/$extension.so" /build/
        )
    done
'

# Three independent Redis processes share only the container loopback interface.
nodes=$(docker run -d "${limits[@]}" --network none --memory 256m --user redis \
    --tmpfs /data:size=32m,mode=1777 redis:7 sh -ec '
    for port in 7000 7001 7002; do
        redis-server --bind 127.0.0.1 --port "$port" --appendonly no --save "" \
            --cluster-enabled yes --cluster-announce-ip 127.0.0.1 \
            --cluster-config-file "nodes-$port.conf" &
    done
    wait
')
docker exec "$nodes" sh -ec '
    redis-server --version
    for port in 7000 7001 7002; do
        timeout 10 sh -c "until redis-cli -p $port ping 2>/dev/null | grep -q PONG; do sleep 0.1; done"
    done
    timeout 30 redis-cli --cluster create 127.0.0.1:7000 127.0.0.1:7001 127.0.0.1:7002 --cluster-yes
    for port in 7000 7001 7002; do
        timeout 15 sh -c "until redis-cli -p $port cluster info | grep -q cluster_state:ok; do sleep 0.1; done"
    done
'

docker run --rm "${limits[@]}" --network "container:$nodes" --memory 384m --user "$(id -u):$(id -g)" \
    --tmpfs /tmp:size=96m,noexec -v "$scratch:/modules:ro" \
    -v "$PWD/src:/app/src:ro" -v "$PWD/config:/app/config:ro" -v "$PWD/vendor:/app/vendor:ro" \
    -v "$PWD/tests:/app/tests:ro" -v "$PWD/composer.json:/app/composer.json:ro" \
    -v "$PWD/e2e/redis-cluster:/app/e2e/redis-cluster:ro" -w /app "$php_image" \
    php -d extension=/modules/redis.so -d extension=/modules/opentelemetry.so \
    vendor/bin/phpunit --no-configuration --cache-directory /tmp/phpunit --fail-on-warning \
    --fail-on-notice --fail-on-deprecation e2e/redis-cluster/RedisClusterTest.php
