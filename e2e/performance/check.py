"""Compare two trusted checkouts with the same PHP executable and dependencies."""
import argparse
import json
from pathlib import Path
from statistics import median
from subprocess import check_output, run


HERE = Path(__file__).resolve().parent
CURRENT = HERE.parents[1]
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("baseline", type=Path)
workloads = parser.add_mutually_exclusive_group()
workloads.add_argument("--cache", action="store_true", help="Compare 0 and 1 ms cache thresholds on 4.4+ checkouts")
workloads.add_argument("--dbal", action="store_true", help="Compare sanitized prepared statements with diagnostics on 4.4+ checkouts")
parser.add_argument("--max-regression", type=int, default=25, help="Allowed median regression in percent")
args = parser.parse_args()
BASELINE = args.baseline.resolve()
if BASELINE == CURRENT or args.max_regression < 0:
    parser.error("Choose another checkout and a nonnegative regression limit.")
PHP = ["php", "-d", "opcache.enable_cli=1"]
run([*PHP, HERE / "memory.php", CURRENT], check=True)
fixture = check_output([*PHP, HERE / "upgrade.php", BASELINE, "produce"])
run([*PHP, HERE / "upgrade.php", CURRENT, "consume"], input=fixture, check=True)


def measure(source, mode, *options):
    if mode == "dbal":
        return json.loads(check_output([*PHP, HERE / "dbal.php", source]))
    return json.loads(check_output([*PHP, HERE / "workload.php", source, mode, *options]))


if args.cache:
    for threshold in ("0", "1"):
        results = {BASELINE: [], CURRENT: []}
        for i in range(6):
            for source in list(results)[::1 if i % 2 == 0 else -1]:
                results[source].append(measure(source, "sampled", threshold))
        for source, rounds in results.items():
            timings = ", ".join(f"{key} {median(row[key] for row in rounds):.2f} us"
                                for key in ("cache", "twig", "median", "p95"))
            print(f"{source.name}, cache threshold {threshold} ms: {timings}")
    raise SystemExit(0)


bare = None if args.dbal else median(measure(CURRENT, "bare")["median"] for _ in range(3))
if bare is not None:
    print(f"Bare workload {bare:.1f} us")
for mode in (("dbal",) if args.dbal else ("unsampled", "sampled")):
    times = {BASELINE: [], CURRENT: []}
    for i in range(5):
        # Alternate the order to reduce warm-up and clock-speed bias.
        for source in list(times)[::1 if i % 2 else -1]:
            times[source].append(measure(source, mode))
    before, after = [median(t["median"] for t in values) for values in times.values()]
    p95 = median(t["p95"] for t in times[CURRENT])
    overhead = "" if bare is None else f", over bare {after - bare:+.1f} us"
    print(f"{mode}: {before:.1f} -> {after:.1f} us, candidate p95 {p95:.1f} us{overhead}")
    if after > (1 + args.max_regression / 100) * before:
        raise SystemExit(f"{mode} median regressed by more than {args.max_regression}%")
