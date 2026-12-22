"""Merge verified Clover statement hits; never average file percentages."""
import argparse
import csv
import math
from collections import Counter, defaultdict
from pathlib import Path
from xml.etree import ElementTree


def read_clover(path):
    root = ElementTree.parse(path).getroot()
    files = {}
    for node in root.findall(".//file"):
        raw = node.get("name").replace("\\", "/")
        if "/app/" not in raw and not raw.startswith("app/"):
            continue
        name = "app/" + raw.split("/app/", 1)[-1].removeprefix("app/")
        statements = {}
        for line in node.findall("line[@type='stmt']"):
            number = int(line.get("num"))
            statements[number] = statements.get(number, False) or int(line.get("count")) > 0
        metric = node.find("metrics")
        files[name] = (int(metric.get("statements")), int(metric.get("coveredstatements")), statements)
    return root.find("project/metrics"), files


def category(total, covered):
    if not total:
        return "not_applicable"
    if not covered:
        return "zero"
    return next(label for threshold, label in (
        (100, "complete"), (90, "adequate"), (75, "improvable"),
        (50, "low"), (0, "very_low"),
    ) if covered * 100 >= threshold * total)


parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("backend", type=Path)
parser.add_argument("baseline", type=Path)
parser.add_argument("output", type=Path)
parser.add_argument("partials", nargs="*", type=Path)
parser.add_argument("--changed", action="append", default=[], help="app path: use only current-revision partials")
parser.add_argument("--before", type=Path, help="existing inventory to use as the pre-iteration comparison")
args = parser.parse_args()
comparison = {}
if args.before:
    with args.before.open(encoding="utf-8-sig", newline="") as source:
        comparison = {row["path"]: row for row in csv.DictReader(source)}
global_metrics, baseline = read_clover(args.baseline)
changed = set(args.changed)
hits = defaultdict(set)
first_scoped = {}
fully_measured = set()
incompatible = set()
for path in args.partials:
    _, scoped = read_clover(path)
    for name, (total, covered, lines) in scoped.items():
        reference = first_scoped.get(name) if name in changed else baseline.get(name) or first_scoped.get(name)
        if reference is not None and reference[0] != total:
            incompatible.add((path.parent.name, name))
            continue
        if name not in baseline or name in changed:
            first_scoped.setdefault(name, (total, covered, lines))
        if total and covered == total:
            fully_measured.add((name, total))
        hits[name].update(number for number, executed in lines.items() if executed)

modules = set("""IdentityAndAccess Lots FarmStructure ManagementPlans Inventory Deliveries
CustomersAndAccounts SuppliersAndCatalogs Vehicles ReportingAndAnalytics Notifications
AuditAndTraceability Geography ReferenceData""".split())
rows, counts = [], Counter()
rollup = defaultdict(lambda: [0, 0, 0, 0, 0])
discrepancies = 0
newly_measured_total = newly_measured_covered = 0
changed_total_delta = 0
for name in sorted(baseline.keys() | {
    p.relative_to(args.backend).as_posix() for p in (args.backend / "app").rglob("*.php")
}):
    parts = name.split("/")[1:-1]
    layer = "/".join(parts[:2] if parts and parts[0] in {"Http", "Console"} else parts[:1])
    module = next((part for part in parts if part in modules), "Shared")
    had_baseline = name in baseline
    needs_scoped = not had_baseline or name in changed
    if needs_scoped and name not in first_scoped:
        if name in changed:
            raise SystemExit(f"Changed app file requires a current-revision partial: {name}")
        rows.append(dict(path=name, module=module, layer=layer, category="unmeasured", disposition="requires_measurement"))
        counts["unmeasured"] += 1
        continue
    total, before, lines = first_scoped[name] if needs_scoped else baseline[name]
    original_total, original_covered = baseline[name][:2] if had_baseline else (0, 0)
    missing = {number for number, covered in lines.items() if not covered}
    newly_hit = missing & hits[name]
    if len(newly_hit) > total - before:
        raise SystemExit(f"Partial hits exceed baseline metric for {name}; check revisions")
    # A scoped 100% proves every line even when Clover emits only a method node
    # for a line counted by its file metric. Do not infer the location otherwise.
    complete = (name, total) in fully_measured
    covered = total if complete else before + len(newly_hit)
    if not had_baseline:
        newly_measured_total += total
        newly_measured_covered += covered
    if name in changed and had_baseline:
        changed_total_delta += total - original_total
    pending = [] if complete else sorted(missing - newly_hit)
    unlocated = total - covered - len(pending)
    discrepancies += int(unlocated != 0)
    label = category(total, covered)
    counts[label] += 1
    r = rollup[module]
    r[0] += total
    r[1] += original_covered
    r[2] += covered
    r[3] += int(total > 0 and covered * 10 < total * 9)
    r[4] += original_total
    rows.append(dict(
        path=name, module=module, layer=layer, executable=total, baseline_covered=original_covered if had_baseline else "",
        baseline_percent=f"{100 * original_covered / original_total:.2f}" if original_total else "",
        combined_covered=covered, combined_percent=f"{100 * covered / total:.2f}" if total else "",
        newly_covered=covered-original_covered if had_baseline else 0, pending_count=total-covered,
        pending_lines=";".join(map(str, pending)),
        unlocated_pending=unlocated, needed_for_90=max(0, math.ceil(total * .9)-covered),
        needed_for_100=total-covered, category=label,
        disposition="requires_review" if total > 0 and covered * 10 < total * 9 else "",
    ))

for row in rows:
    earlier = comparison.get(row["path"], {})
    row["before_iteration_covered"] = earlier.get("combined_covered", "")
    row["before_iteration_percent"] = earlier.get("combined_percent", "")
headers = "path module layer executable baseline_covered baseline_percent before_iteration_covered before_iteration_percent combined_covered combined_percent newly_covered pending_count pending_lines unlocated_pending needed_for_90 needed_for_100 category disposition".split()
args.output.parent.mkdir(parents=True, exist_ok=True)
with args.output.open("w", newline="", encoding="utf-8-sig") as output:
    writer = csv.DictWriter(output, headers)
    writer.writeheader()
    writer.writerows(rows)
print("Categories:", dict(counts), "metric/line discrepancies:", discrepancies)
if incompatible:
    print("Ignored partial files with different statement metrics:", sorted(incompatible))
new_hits = sum(row.get("newly_covered", 0) for row in rows)
total, covered = (int(global_metrics.get(k)) for k in ("statements", "coveredstatements"))
print(f"Global measured {covered}/{total}; new baseline hits {new_hits}; "
      f"baseline-scope projection {(covered+new_hits)/(total+changed_total_delta):.4%}")
print(f"New scope measured {newly_measured_covered}/{newly_measured_total}; "
      f"reconciled-scope projection {(covered+new_hits+newly_measured_covered)/(total+changed_total_delta+newly_measured_total):.4%}")
for module, (total, before, after, below, baseline_total) in sorted(rollup.items()):
    if total:
        previous = f"{before/baseline_total:.2%}" if baseline_total else "unmeasured"
        print(f"{module}: {previous} -> {after/total:.2%}; remaining {total-after}; below 90%: {below}")
