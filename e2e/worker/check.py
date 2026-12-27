"""Exercise two persistent PHP workers and verify the Collector's actual exports."""
from array import array
from collections import Counter, deque
from concurrent.futures import ThreadPoolExecutor
from http.client import HTTPConnection
import json
import os
from pathlib import Path
from random import Random
from statistics import median, quantiles
from threading import local
from time import monotonic, sleep

PORT = int(os.getenv("WORKER_PORT", "28470"))
TOKEN = os.environ["TRACEWAY_TEST_TOKEN"]
COUNT = int(os.getenv("REQUESTS", "1000"))
OUTPUT = Path(os.environ["WORKER_OUTPUT"]) / "telemetry.jsonl"
KEEP_ALIVE = os.getenv("KEEP_ALIVE") == "1"
RPS = int(os.getenv("TARGET_RPS", "0"))
PERCENT = int(os.getenv("SAMPLED_PERCENT", "100"))
if not 1 <= PERCENT <= 100 or RPS < 0 or COUNT < 100:
    raise ValueError("Require 1..100 SAMPLED_PERCENT, nonnegative TARGET_RPS and at least 100 REQUESTS")
# Select traces independently of the route, including both diagnostic requests.
rng = Random(43)
sampled = {i for i in range(1, COUNT + 1) if i <= 2 or rng.randrange(100) < PERCENT}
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
    flag = "01" if i in sampled or i > COUNT else "00"
    headers = {"traceparent": f"00-{i:032x}-1234567890abcdef-{flag}"}
    if i % 2:
        headers["baggage"] = f"experiment=run-{i},other=private-baggage"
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
            if path.startswith("/items/"):
                assert response.headers["X-Test-Baggage"] == ("current" if i % 2 else "empty"), i
        return (response.headers["X-Test-Worker"], int(response.headers["X-Test-Number"]),
                int(response.headers["X-Test-Heap"]), (monotonic() - start) * 1000,
                int(response.headers["X-Test-Previous-Live"]), int(response.headers["X-Test-Rss-KiB"]))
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

# Index compact numeric arrays by worker sequence. Responses can finish out of order.
workers = {}
latencies = array("d")
resident = array("Q")


def observe(result):
    worker, number, heap, elapsed, live, rss = result
    assert 1 <= number <= COUNT + 1
    if worker not in workers:
        assert len(workers) < 2, "Unexpected worker restart"
        workers[worker] = array("Q"), array("Q")
    heaps, retained = workers[worker]
    if number > len(heaps):
        missing = number - len(heaps)
        heaps.extend(array("Q", [0]) * missing)
        retained.extend(array("Q", [0]) * missing)
    assert not heaps[number - 1] and heap, "Duplicate response or missing heap measurement"
    heaps[number - 1] = heap
    retained[number - 1] = live
    latencies.append(elapsed)
    resident.append(rss)
    if len(latencies) % (min(100000, RPS * 3600) if RPS else 100000) == 0:
        print(f"Checked {len(latencies)} responses, median RSS {median(resident[-1000:]):.0f} KiB, "
              f"recent live PHP bytes {[median(values[-500:]) for _, values in workers.values()]}", flush=True)


pending = deque()
started = monotonic()
try:
    with ThreadPoolExecutor(max_workers=6) as clients:
        for i in range(1, COUNT + 1):
            # Limit queued work when the server falls behind the requested rate.
            if len(pending) >= 12:
                observe(pending.popleft().result())
            if RPS:
                delay = started + (i - 1) / RPS - monotonic()
                if delay > 0:
                    sleep(delay)
            pending.append(clients.submit(fetch, i))
        for future in pending:
            observe(future.result())
finally:
    for connection in connections:
        connection.close()
duration = monotonic() - started
print(f"Elapsed {duration:.2f} s, achieved {COUNT / duration:.1f} req/s, sampled {len(sampled)}/{COUNT}")
if RPS:
    assert COUNT / duration >= 0.95 * RPS, "Throughput below 95% of target"
assert len(workers) == 2, "Unexpected worker restart or missing worker"
assert len(latencies) == COUNT and sum(len(heaps) for heaps, _ in workers.values()) == COUNT + 1
for heaps, retained in workers.values():
    # The readiness probe consumed sequence number 1 on one worker.
    if not heaps[0]:
        heaps.pop(0)
        retained.pop(0)
    assert len(heaps) >= 10 and all(heaps), "Missing worker response"
    assert heaps[-1] <= heaps[len(heaps) // 2] + 8 * 1024**2, "Heap growth"
    # Compare windows, so the last request type and a periodic metric flush do not bias the result.
    window = min(500, len(retained) // 5)
    mid = len(retained) // 2
    baseline = median(retained[mid - window:mid])
    final = median(retained[-window:])
    print("Median live PHP bytes at midpoint and end:", baseline, final)
    assert final <= baseline + 1024**2, "Retained PHP memory grew by more than 1 MiB"
window = min(1000, COUNT // 5)
midpoint = COUNT // 2
rss_mid = median(resident[midpoint - window:midpoint])
rss_end = median(resident[-window:])
assert rss_mid and rss_end, "Linux worker RSS is missing"
print("Process RSS at midpoint and end (KiB):", rss_mid, rss_end)
assert rss_end <= rss_mid + 32 * 1024, "Process RSS grew by more than 32 MiB"
times = quantiles(latencies[50:], n=100)
print(f"{COUNT} responses, p50 {times[49]:.2f} ms, p95 {times[94]:.2f} ms, p99 {times[98]:.2f} ms")
print("Requests and peak allocated bytes per worker", [(len(h), max(h)) for h, _ in workers.values()])
assert times[94] < 1000, "Worker p95 exceeded the one-second CI guardrail"


def inspect(lines):
    roots = Counter()
    totals = Counter()
    detail = set()
    drops = False
    for line in lines:
        for secret in [TOKEN, "private-value", "private-literal", "private-cache-key", "private-baggage", "experiment=run-"]:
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
                    if i == COUNT + 1:
                        continue
                    assert i in sampled, "Unexpected trace for an unsampled or unknown request"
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
                    if i <= 10 or i % 20 not in (0, 1, 2):
                        assert int(attrs["traceway.db.query.max_repeat_count"]["intValue"]) == 2
                        assert int(attrs["traceway.db.query.n_plus_one_candidates"]["intValue"]) == 1
                    else:
                        assert "traceway.db.query.max_repeat_count" not in attrs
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
        if roots.keys() == sampled and drops:
            assert detail == {"kernel.request", "cache.get"}, detail
            assert all(roots[i] == 1 and 1 <= totals[i] <= 10 for i in sampled)
            assert totals[1] == 10
            print(f"Verified {sum(totals.values())} spans, {len(roots)} unique request traces")
            break
else:
    raise RuntimeError("Collector did not receive the expected traces")
