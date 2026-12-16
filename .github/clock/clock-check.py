#!/usr/bin/env python3
"""Clock-read checker (practice-stack docs/program/packages/CLOCK-AUTHORITY.md).

Every current-time read in a repository is CLINIC time (business facts: through the clinic helper) or WALL time
(plumbing: retries, leases, token/session expiry, TTLs, rate windows, audit recorded_at, outside-service stamps).
This finds raw reads (SQL clock functions and the language's own clock calls) outside the clock helper and fails on
any that is neither marked nor classified:

  - a WALL read in application code carries the marker "simclinic-clock: real (<reason>)" on its line or on the
    comment line just above it (SQL clock functions in OpenEMR module code cannot be marked: they follow the request's
    database session clock, so they are bound as parameters instead);
  - an existing read is classified in .github/clock/clock-reads.json ("reads": path, kind, text, count, clock,
    action, reason). An entry whose read is gone is stale and fails too, so the inventory stays true.

  python3 .github/clock/clock-check.py              # check (exit 0 clean, 1 findings)
  python3 .github/clock/clock-check.py --inventory  # every read as JSON on stdout, marked ones included
  python3 .github/clock/clock-check.py --draft      # JSON entries (clock "?") for unclassified reads, for review
  python3 .github/clock/clock-check.py --prune      # rewrite the allowlist without stale entries
  --config PATH                                     # another allowlist file (tests, drafting)

Canonical copy: practice-stack cli/data/clock/clock-check.py; every repository carries it byte for byte
(practice-stack cli/data/clock-gate-presence.py checks that, and the gate: line).
"""
import fnmatch
import glob
import json
import os
import re
import sys

MARKER = "simclinic-clock: real"
CONFIG = os.path.join(".github", "clock", "clock-reads.json")
CLOCKS = {"CLINIC", "WALL", "OWNER"}
ACTIONS = {"bind", "helper", "mark", "ddl", "none"}
DEFAULT_EXCLUDE = [
    ".git", ".github", "vendor", "node_modules", ".venv", "venv", "__pycache__", "dist", "build", "coverage", "tests", "test",
    "__tests__", "fixtures", "docs", "*.md", "*.min.js", "*.test.*", "*.spec.*", "test_*.py", "*_test.py", "*Test.php",
    "conftest.py", "test*", "Test*",
]
# The clock helpers themselves (CLOCK-AUTHORITY.md "Helpers"): the only places a raw read belongs.
HELPERS = {"SimClinicNow.php", "SimClinicClock.php", "RealClock.php", "simclinic_clock.py", "simclinic-clock.ts",
           "simclinic_clock.js"}
EXTENSIONS = {".php", ".inc", ".sql", ".py", ".ts", ".tsx", ".js", ".mjs", ".cjs"}

# SQL clock functions. NOW() must be upper case: lower-case now() in PHP is Laravel's helper (its own kind below).
# Use (?<!->) instead of excluding '>' in the character class so comparison operators like expiry>NOW() are caught.
SQL = re.compile(r"(?<!->)(?<![\w$:.])(?:NOW|(?i:CURDATE|CURRENT_DATE|CURTIME|CURRENT_TIME|UTC_TIMESTAMP|UTC_DATE|UTC_TIME|SYSDATE"
                 r"|UNIX_TIMESTAMP|LOCALTIMESTAMP|LOCALTIME|CURRENT_TIMESTAMP))\s*\(\s*\d?\s*\)"
                 r"|(?<![\w$])(?i:CURRENT_TIMESTAMP)\b(?!\s*\()")
LANG = {
    "php": [
        ("php-time", re.compile(r"(?<![\w$>:\\])\\?(?:time|mktime)\(\s*\)")),
        ("php-microtime", re.compile(r"(?<![\w$>:\\])\\?(?:microtime|hrtime)\(")),
        ("php-date", re.compile(r"(?<![\w$>:\\])\\?(?:g?date|idate)\(")),
        ("php-strtotime", re.compile(r"(?<![\w$>:\\])\\?strtotime\(\s*['\"](?i:now|today|tomorrow|yesterday|midnight|[+-]|next |last |this )")),
        ("php-datetime", re.compile(r"new\s+\\?(?:[\w\\]*\\)?DateTime(?:Immutable)?\(\s*(?:\)|['\"](?i:now|today|tomorrow|yesterday|midnight|[+-]))")),
        ("php-date-create", re.compile(r"(?<![\w$>:\\])\\?date_create(?:_immutable)?\(\s*(?:\)|['\"](?i:now)['\"])")),
        ("php-carbon", re.compile(r"Carbon(?:Immutable)?::(?:now|today)\(")),
        ("php-local-utc", re.compile(r"::getLocalDateAsUTC\(")),
        ("php-laravel-now", re.compile(r"(?<![\w$>:\\.])(?:now|today)\(\s*\)")),
    ],
    "py": [
        ("py-now", re.compile(r"\b(?:datetime|dt)\.(?:now|utcnow|today)\(")),
        ("py-today", re.compile(r"(?<![\w.])date\.today\(")),
        ("py-time", re.compile(r"\btime\.time(?:_ns)?\(\)")),
    ],
    "js": [
        ("js-date-now", re.compile(r"\bDate\.now\(\)")),
        ("js-new-date", re.compile(r"\bnew\s+Date\(\s*\)")),
    ],
}
LANG_OF = {".php": "php", ".inc": "php", ".py": "py", ".ts": "js", ".tsx": "js", ".js": "js", ".mjs": "js", ".cjs": "js"}
COMMENT = re.compile(r"^\s*(?://|#|\*|/\*|--)")
# These read the clock only with one argument (the format or the relative expression); with a base time they do not.
ONE_ARG = {"php-date", "php-strtotime"}
DEFINITION = re.compile(r"(?:\bfunction|\bdef|::|->)\s*$")


def arg_count(line, start):
    """Top-level arguments of the call whose name starts at start (a rough, string-aware count)."""
    i = line.find("(", start)
    if i < 0:
        return None
    depth, count, any_arg, quote = 0, 0, False, None
    for ch in line[i:]:
        if quote:
            if ch == quote:
                quote = None
            continue
        if ch in "'\"":
            quote, any_arg = ch, True
        elif ch in "([{":
            depth += 1
            if depth > 1:
                any_arg = True
        elif ch in ")]}":
            depth -= 1
            if depth == 0:
                return count + 1 if any_arg else 0
        elif ch == "," and depth == 1:
            count += 1
        elif not ch.isspace():
            any_arg = True
    return None  # continues on the next line: treat as more than one argument


def load(root, path=None):
    path = path or os.path.join(root, CONFIG)
    if not os.path.isfile(path):
        sys.exit(f"clock-check: {CONFIG} is missing (see practice-stack docs/program/packages/CLOCK-AUTHORITY.md)")
    with open(path, encoding="utf-8") as fh:
        return json.load(fh)


def skip(name, patterns):
    return any(fnmatch.fnmatch(name, p) for p in patterns)


def files(root, scan):
    excludes = DEFAULT_EXCLUDE + scan.get("exclude", [])
    helpers = set(scan.get("helpers", []))
    excludes = excludes + [h for h in HELPERS]
    tops = []
    for pattern in scan.get("include", ["."]):
        tops += sorted(glob.glob(os.path.join(root, pattern))) if any(c in pattern for c in "*?[") else [os.path.join(root, pattern)]
    for top in tops:
        base = os.path.normpath(top)
        if os.path.isfile(base):
            walk = [(os.path.dirname(base), [], [os.path.basename(base)])]
        else:
            walk = os.walk(base)
        for dirpath, dirs, names in walk:
            rel_dir = os.path.relpath(dirpath, root)
            dirs[:] = sorted(d for d in dirs if not skip(d, excludes)
                             and not skip(os.path.normpath(os.path.join(rel_dir, d)), excludes))
            for name in sorted(names):
                rel = os.path.normpath(os.path.join(rel_dir, name))
                ext = os.path.splitext(name)[1]
                if ext in EXTENSIONS and not skip(name, excludes) and not skip(rel, excludes) and rel not in helpers:
                    yield rel


def normalize(text):
    return re.sub(r"\s+", " ", text.strip())[:200]


def reads(root, scan):
    clinic_calls = [re.compile(p) for p in scan.get("clinic_calls", [])]
    sql_markable = scan.get("sql") == "mark"
    out = []
    for rel in files(root, scan):
        try:
            with open(os.path.join(root, rel), encoding="utf-8", errors="replace") as fh:
                lines = fh.read().split("\n")
        except OSError:
            continue
        lang = LANG_OF.get(os.path.splitext(rel)[1])
        for i, line in enumerate(lines):
            if COMMENT.match(line) or len(line) > 2000:
                continue
            found = [("sql", m) for m in SQL.finditer(line)]
            for kind, pattern in LANG.get(lang, []):
                found += [(kind, m) for m in pattern.finditer(line)]
            if not found:
                continue
            above = lines[i - 1] if i else ""
            marked = MARKER in line or (COMMENT.match(above) is not None and MARKER in above)
            for kind, m in found:
                if DEFINITION.search(line[:m.start()]):
                    continue
                if kind in ONE_ARG and arg_count(line, m.start()) != 1:
                    continue
                if any(p.search(m.group(0)) or p.search(line[max(0, m.start() - 40):m.end()]) for p in clinic_calls):
                    continue
                out.append({"path": rel, "line": i + 1, "kind": kind, "text": normalize(line),
                            "marked": marked and (kind != "sql" or sql_markable)})
    return out


def key(entry):
    return (entry["path"], entry["kind"], entry["text"])


def main(argv):
    root = os.getcwd()
    config_path = argv[argv.index("--config") + 1] if "--config" in argv else os.path.join(root, CONFIG)
    config = load(root, config_path)
    scan = config.get("scan", {})
    found = reads(root, scan)
    if "--inventory" in argv:
        json.dump(found, sys.stdout, indent=1)
        print()
        return 0
    allowed = {}
    problems = []
    for entry in config.get("reads", []):
        if entry.get("clock") not in CLOCKS or entry.get("action") not in ACTIONS or not entry.get("reason", "").strip():
            problems.append(f"  allowlist entry without clock/action/reason: {entry.get('path')} {entry.get('text', '')[:80]}")
        allowed[key(entry)] = allowed.get(key(entry), 0) + int(entry.get("count", 1))
    remaining = dict(allowed)
    unclassified = []
    for read in found:
        if read["marked"]:
            continue
        k = key(read)
        if remaining.get(k, 0) > 0:
            remaining[k] -= 1
        else:
            unclassified.append(read)
    stale = [(k, n) for k, n in remaining.items() if n > 0]
    if "--draft" in argv:
        grouped = {}
        for read in unclassified:
            grouped.setdefault(key(read), {"path": read["path"], "kind": read["kind"], "text": read["text"], "count": 0,
                                           "clock": "?", "action": "?", "reason": ""})["count"] += 1
        json.dump(list(grouped.values()), sys.stdout, indent=1)
        print()
        return 0
    if "--prune" in argv:
        kept = []
        for entry in config.get("reads", []):
            k = key(entry)
            used = allowed[k] - remaining.get(k, 0)
            if used > 0:
                entry["count"] = min(int(entry.get("count", 1)), used)
                allowed[k] -= entry["count"]
                remaining[k] = max(0, remaining.get(k, 0))
                kept.append(entry)
        config["reads"] = kept
        with open(config_path, "w", encoding="utf-8") as fh:
            json.dump(config, fh, indent=1, ensure_ascii=False)
            fh.write("\n")
        print(f"  pruned to {len(kept)} entries")
        return 0
    for read in unclassified:
        problems.append(f"  {read['path']}:{read['line']}\t{read['kind']}\t{read['text'][:140]}")
    for (path, kind, text), n in stale:
        problems.append(f"  stale allowlist entry ({n} unused): {path}\t{kind}\t{text[:120]}")
    owner = sum(int(e.get("count", 1)) for e in config.get("reads", []) if e.get("clock") == "OWNER")
    todo = sum(int(e.get("count", 1)) for e in config.get("reads", []) if e.get("action") not in ("none", None))
    marked = sum(1 for r in found if r["marked"])
    if problems:
        print("\n".join(problems))
        print(f"  FAIL clock reads: {len(unclassified)} unclassified, {len(stale)} stale (CLOCK-AUTHORITY.md: route clinic"
              f" time through the clock helper, mark wall reads '{MARKER} (<reason>)', or classify)", file=sys.stderr)
        return 1
    print(f"  PASS clock reads: {len(found)} reads, {marked} marked wall, {len(found) - marked} classified"
          f" ({todo} still to convert, {owner} awaiting an owner decision)", file=sys.stderr)
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
