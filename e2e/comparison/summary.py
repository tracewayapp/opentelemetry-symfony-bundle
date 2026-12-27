"""Summarize the isolated HTTP comparison for a CI job or a local run."""
import json
import sys
from pathlib import Path
from statistics import median

runs = json.loads(Path(sys.argv[1]).read_text())
if [run["scenario"] for run in runs] != ["request", "unsampled", "controller", "cache", "cache-filtered"]:
    raise SystemExit("Expected the complete SCENARIO=suite output.")

runtime = runs[0]["runtime"]
print("## Symfony request comparison\n")
print(f"PHP {runtime['php']}, Symfony {runtime['symfony']}, OpenTelemetry SDK {runtime['sdk']}, "
      f"Worldia {runs[0]['results']['worldia']['version']}.")
print("Each cell shows median µs per request and exported spans per request. "
      "The default request scenario differs in span count. Timings are informational.\n")
print("| Scenario | Symfony | Traceway | Worldia | Traceway median heap change |")
print("| --- | ---: | ---: | ---: | ---: |")
for run in runs:
    if run["runtime"] != runtime:
        raise SystemExit("The runtime changed between scenarios.")
    results = run["results"]
    cells = []
    for mode in ("baseline", "traceway", "worldia"):
        row = results[mode]
        cells.append(f"{row['median_us_per_request']:.2f} µs / {len(row['spans_per_request'])}")
    retained = median(results["traceway"]["retained_bytes_deltas"])
    print(f"| {run['scenario']} | {' | '.join(cells)} | {retained:+.0f} B |")
    if retained > 65536:
        raise SystemExit(f"Traceway retained more than 64 KiB after collection in {run['scenario']}.")
