"""Exercise two persistent PHP workers and verify the Collector's actual exports."""
from collections import Counter, defaultdict
from concurrent.futures import ThreadPoolExecutor
from http.client import HTTPConnection
import json
import os
from pathlib import Path
from statistics import median, quantiles
from threading import local
from time import monotonic, sleep

PORT = int(os.getenv("WORKER_PORT", "28470"))
TOKEN = os.environ["TRACEWAY_TEST_TOKEN"]
COUNT = int(os.getenv("REQUESTS", "1000"))
OUTPUT = Path(os.environ["WORKER_OUTPUT"]) / "telemetry.jsonl"
KEEP_ALIVE = os.getenv("KEEP_ALIVE") == "1"
client = local()
connections = []


def fetch(i):
    reuse = KEEP_ALIVE and i <= COUNT
    if reuse and hasattr(client, "connection"):
        connection = client.connection
    else:
        connection = HTTPConnection("127.0.0.1", PORT, timeout=10)
        if reuse:
            client.connection = connection
            connections.append(connection)
    headers = {"traceparent": f"00-{i:032x}-1234567890abcdef-01"}
    if i <= 2:
        headers["X-Traceway-Diagnostics"] = TOKEN if i == 1 else "unauthorized"
    path, expected = {0: ("/fail", 500), 1: ("/missing", 404), 2: ("/stream", 200)}.get(
        i % 20 if i > 10 else -1, (f"/items/{i}", 200)
    )
    start = monotonic()
    try:
        connection.request("GET", path + "?token=private-value", headers=headers)
        response = connection.getresponse()
        content = response.read()
        assert response.status == expected, (i, response.status)
        if expected == 200:
            assert content == (b"x" if path == "/stream" else str(i).encode()), i
        return (response.headers["X-Test-Worker"], int(response.headers["X-Test-Number"]),
                int(response.headers["X-Test-Heap"]), (monotonic() - start) * 1000,
                int(response.headers["X-Test-Previous-Live"]))
    finally:
        if not reuse:
            connection.close()


for attempt in range(45):
    try:
        fetch(COUNT + 1)
        break
    except (OSError, AssertionError):
        sleep(1)
else:
    raise RuntimeError("Worker did not become ready")

workers = defaultdict(list)
try:
    with ThreadPoolExecutor(max_workers=6) as clients:
        results = list(clients.map(fetch, range(1, COUNT + 1)))
finally:
    for connection in connections:
        connection.close()
for worker, number, heap, elapsed, previous_live in results:
    workers[worker].append((number, heap, previous_live))
assert len(workers) == 2, "Unexpected worker restart or missing worker"
for samples in workers.values():
    samples.sort()
    assert len(samples) >= 10
    assert all(b[0] == a[0] + 1 for a, b in zip(samples, samples[1:])), "Missing worker response"
    assert samples[-1][1] <= samples[len(samples) // 2][1] + 8 * 1024**2, "Heap growth"
    # Compare windows, so the last request type and a periodic metric flush do not bias the result.
    window = min(500, len(samples) // 5)
    mid = len(samples) // 2
    baseline = median(row[2] for row in samples[mid - window:mid])
    final = median(row[2] for row in samples[-window:])
    print("Median live PHP bytes after GC at midpoint and end:", baseline, final)
    assert final <= baseline + 1024**2, "Retained PHP memory grew by more than 1 MiB"
times = quantiles([r[3] for r in results[50:]], n=100)
print(f"{COUNT} responses, p50 {times[49]:.2f} ms, p95 {times[94]:.2f} ms, p99 {times[98]:.2f} ms")
print("Requests and peak allocated bytes per worker", [(len(v), max(h for _, h, _ in v)) for v in workers.values()])
assert times[94] < 1000, "Worker p95 exceeded the one-second CI guardrail"


def inspect(lines):
    roots = Counter()
    totals = Counter()
    detail = set()
    drops = False
    for line in lines:
        for secret in [TOKEN, "private-value", "private-literal", "private-cache-key"]:
            assert secret not in line, "Private data found in export"
        data = json.loads(line)
        for resource in data.get("resourceMetrics", []):
            for scope in resource["scopeMetrics"]:
                for metric in scope["metrics"]:
                    if metric["name"] == "traceway.instrumentation.events":
                        for point in metric["sum"]["dataPoints"]:
                            if any(a["key"] == "traceway.reason" and a["value"].get("stringValue") == "span.limit"
                                   for a in point["attributes"]):
                                drops |= int(point["asInt"]) > 0
        for resource in data.get("resourceSpans", []):
            for scope in resource["scopeSpans"]:
                for span in scope["spans"]:
                    i = int(span["traceId"], 16)
                    if i > COUNT:
                        continue
                    totals[i] += 1
                    if span["name"] in ("kernel.request", "cache.get"):
                        assert i == 1, "Unexpected diagnostic span"
                        detail.add(span["name"])
                    if span["kind"] != 2:
                        continue
                    roots[i] += 1
                    assert span["parentSpanId"] == "1234567890abcdef"
                    attrs = {a["key"]: a["value"] for a in span["attributes"]}
                    events = [e for e in span.get("events", []) if e["name"] == "traceway.db.query"]
                    assert len(events) == int(i == 1), "Diagnostic state escaped its request"
                    if i <= 2:
                        assert "REDACTED" in str(attrs["http.request.header.x-traceway-diagnostics"])
                    if i == 1:
                        assert int(attrs["traceway.spans_dropped"]["intValue"]) > 0
                        assert int(attrs["traceway.db.capture_dropped"]["intValue"]) == 1
    return roots, totals, detail, drops


for attempt in range(20):
    sleep(0.5)
    if OUTPUT.exists():
        try:
            with OUTPUT.open() as stream:
                roots, totals, detail, drops = inspect(stream)
        except json.JSONDecodeError:
            continue
        if len(roots) == COUNT and drops:
            assert detail == {"kernel.request", "cache.get"}, detail
            assert all(roots[i] == 1 and 1 <= totals[i] <= 10 for i in range(1, COUNT + 1))
            assert totals[1] == 10
            print(f"Verified {sum(totals.values())} spans, {len(roots)} unique request traces")
            break
else:
    raise RuntimeError("Collector did not receive the expected traces")
