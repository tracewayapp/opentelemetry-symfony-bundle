"""Check the example against real, isolated Collector, Prometheus and Grafana processes."""

import base64
import json
import math
import os
import secrets
import subprocess
import time
from pathlib import Path
from urllib.parse import urlencode

ROOT = Path(__file__).resolve().parents[1]
IMAGE = "grafana/otel-lgtm:0.44.0@sha256:9fe7517699e00adb1573b52f5c6217813b1360090629e1f115e2d9f5721a53a2"
PASSWORD = secrets.token_hex(16)
START = """
set -eu
cd /monitoring
/otel-lgtm/otelcol-contrib/otelcol-contrib validate --config=collector.yaml
/otel-lgtm/prometheus/promtool check config prometheus.yml
/otel-lgtm/prometheus/promtool test rules alerts.test.yml

# Only the test scrape interval changes. Keep all services inside this network namespace.
sed 's/scrape_interval: 15s/scrape_interval: 1s/' prometheus.yml >/tmp/prometheus.yml
cp alerts.yml /tmp/alerts.yml
/otel-lgtm/otelcol-contrib/otelcol-contrib --config=collector.yaml &
/otel-lgtm/prometheus/prometheus --config.file=/tmp/prometheus.yml --storage.tsdb.path=/tmp/metrics --web.listen-address=127.0.0.1:9090 &
export GF_SERVER_HTTP_ADDR=127.0.0.1 GF_PATHS_PROVISIONING=/tmp/provisioning
export GF_PATHS_DATA=/tmp/grafana GF_PATHS_PLUGINS=/tmp/plugins GF_PLUGINS_PREINSTALL_DISABLED=true
export GF_AUTH_ANONYMOUS_ENABLED=false GF_ANALYTICS_REPORTING_ENABLED=false GF_LOG_LEVEL=warn
mkdir -p /tmp/provisioning
exec /otel-lgtm/grafana/bin/grafana server --homepath=/otel-lgtm/grafana
"""


def docker(*args, data=None):
    try:
        return subprocess.run(
            ["docker", *args], input=data, stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=True
        ).stdout
    except subprocess.CalledProcessError as error:
        raise RuntimeError(error.stderr.decode().strip()) from None


def request(container, port, path, payload=None):
    args = ["exec", "-i", container, "curl", "-fsS", "--max-time", "5"]
    if port == 3000:
        args += ["-u", "admin:" + PASSWORD]
    if payload is not None:
        kind = "application/x-protobuf" if port == 4318 else "application/json"
        if not isinstance(payload, bytes):
            payload = json.dumps(payload).encode()
        args += ["-H", "Content-Type: " + kind, "--data-binary", "@-"]
    result = docker(*args, f"http://127.0.0.1:{port}{path}", data=payload)
    if port != 4318:
        return json.loads(result)


def wait_for(probe, description):
    deadline = time.monotonic() + 45
    while time.monotonic() < deadline:
        try:
            if probe():
                return
        except RuntimeError:
            pass
        time.sleep(0.4)
    raise RuntimeError("Timed out waiting for " + description)


def check(container, batches):
    wait_for(lambda: request(container, 3000, "/api/health")["database"] == "ok", "Grafana")
    print("Collector configuration, Prometheus rules and alert tests passed.")
    dashboard = json.loads((ROOT / "symfony.json").read_text())
    uid = "traceway-test"
    request(container, 3000, "/api/datasources", {
        "uid": uid, "name": "Test", "type": "prometheus", "access": "proxy", "url": "http://127.0.0.1:9090",
    })
    proxy = "/api/datasources/proxy/uid/" + uid

    def query(expr):
        path = proxy + "/api/v1/query?" + urlencode({"query": expr})
        return request(container, 3000, path)["data"]["result"]

    for index, batch in enumerate(batches, 1):
        request(container, 4318, "/v1/metrics", base64.b64decode(batch))
        wait_for(
            lambda: query('traceway_messaging_messages_failed_total{job="shop",instance="shop-1"} == ' + str(index)),
            "cumulative worker failures",
        )

    request(container, 3000, "/api/dashboards/import", {
        "dashboard": dashboard,
        "overwrite": True,
        "inputs": [{"name": "DS_PROMETHEUS", "type": "datasource", "pluginId": "prometheus", "value": uid}],
    })
    saved = request(container, 3000, "/api/dashboards/uid/" + dashboard["uid"])["dashboard"]
    variable = saved["templating"]["list"][0]
    assert variable["datasource"]["uid"] == uid, variable
    selector = variable["query"].removeprefix("label_values(").removesuffix(", job)")
    path = "/api/v1/label/job/values?" + urlencode({"match[]": selector})
    assert request(container, 3000, proxy + path)["data"] == ["shop"]
    checked = 0
    for panel in saved["panels"]:
        if panel["type"] == "row":
            continue
        assert panel["datasource"]["uid"] == uid, panel["title"]
        for target in panel["targets"]:
            expr = target["expr"].replace("${job:regex}", "shop")
            samples = query(expr)
            assert samples and all(math.isfinite(float(s["value"][1])) for s in samples), expr
            if panel["title"] == "5xx share":
                assert math.isclose(float(samples[0]["value"][1]), 0.5), samples
            if panel["title"] == "Busiest routes":
                assert samples[0]["metric"]["http_route"] == "/orders/{id}", samples
            checked += 1
    assert checked == sum(len(p.get("targets", [])) for p in dashboard["panels"]) > 0
    print(f"Imported {saved['title']} and verified {checked} queries with two real OTLP batches.")


def main():
    batches = subprocess.check_output(
        ["php", str(ROOT / "tests" / "emit.php")], env={**os.environ, "OTEL_PHP_AUTOLOAD_ENABLED": "false"}
    ).splitlines()
    assert len(batches) == 2
    container = docker(
        "run", "--pull=never", "--detach", "--network", "none", "--mount", f"type=bind,source={ROOT},target=/monitoring,readonly",
        "--env", "GF_SECURITY_ADMIN_PASSWORD=" + PASSWORD, "--entrypoint", "/bin/sh", IMAGE, "-c", START,
    ).decode().strip()
    try:
        check(container, batches)
    except Exception:
        subprocess.run(["docker", "logs", "--tail", "45", container])
        raise
    finally:
        docker("rm", "--force", "--volumes", container)


if __name__ == "__main__":
    main()
