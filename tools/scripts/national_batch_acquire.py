"""
Step 149 - acquisition (Python side) of the complete national leagues of the UEFA teams, in API-Football batches of <= 20 fixtures.

This script ONLY talks to the API and writes replay files on disk. It never touches the database: the files are imported by the
Laravel command `robetting:import-national-leagues`, which replays them through the existing importers (league / teams / fixtures /
statistics / events / lineups / player statistics), so there is a single import logic.

Layout (storage/app/imports/uefa_census/replay/<league>_<season>/):
  leagues.json   body of GET /leagues?id=&season=            (needed by ApiFootballLeagueImporter)
  teams.json     body of GET /teams?league=&season=          (needed by ApiFootballTeamSyncService)
  fixtures.json  body of GET /fixtures?league=&season=       (needed by ApiFootballFixtureSyncService)
  batches/batch_NNNN.json  {"ids": [...], "body": <body of GET /fixtures?ids=a-b-...>}   (<= 20 fixtures: statistics, events, lineups, players)
checkpoint.json (one level up) records, per league-season, the fixture ids already acquired: a re-run only requests what is missing.

Safety (same Api class as uefa_domestic_census.py): DRY-RUN by default (`plan` never calls the API; `acquire` calls it only with
--execute), --max-calls cap on real requests, --reserve daily-quota floor, <= 120 requests/minute, disk cache, calls.jsonl log.

Steps:
  plan     calls needed for the selection, split in onboarding (leagues+teams+fixtures list) and batches; no HTTP
  acquire  fetch what is missing (resumable); stops cleanly on the call cap / quota reserve / HTTP 401-403-429
  verify   batch vs single endpoints for a few fixtures (events / lineups / players; statistics were checked in Step 148):
           3 calls per fixture, cached, hard-capped by --max-calls; writes verify_report.json
  derive   NO HTTP: builds leagues.json / teams.json from responses already in the cache (marked "derived": true) so the Laravel
           dry-run can be rehearsed offline. Never use derived files for the real import (teams.json lacks country/founded).

Examples:
  py -3 tools/scripts/national_batch_acquire.py plan --scope league_phase
  py -3 tools/scripts/national_batch_acquire.py acquire --leagues 88 --seasons 2025 --execute --max-calls 40
"""
import argparse
import json
import math
import sys
from datetime import datetime, timezone
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import uefa_domestic_census as base  # noqa: E402  (shared Api client / constants)

BATCH = 20


def load_manifest(d):
    return json.loads((d / "leagues_manifest.json").read_text(encoding="utf-8"))


def selection(a, manifest):
    out = []
    for lid, m in sorted(manifest.items(), key=lambda kv: int(kv[0])):
        if a.leagues and int(lid) not in a.leagues:
            continue
        if a.scope == "league_phase" and m["perimeter"] != "league_phase":
            continue
        for y in a.seasons:
            if str(y) in m["seasons"]:
                out.append((lid, y, m))
    return out


def ckpt_path(d):
    return d / "replay" / "checkpoint.json"


def load_ckpt(d):
    p = ckpt_path(d)
    return json.loads(p.read_text(encoding="utf-8")) if p.exists() else {}


def save_ckpt(d, c):
    p = ckpt_path(d)
    p.parent.mkdir(parents=True, exist_ok=True)
    tmp = p.with_suffix(".tmp")
    tmp.write_text(json.dumps(c, indent=1), encoding="utf-8")
    tmp.replace(p)


def wants_batches(m, details):
    return m["coverage"]["statistics"] or (details == "all" and (m["coverage"]["events"] or m["coverage"]["lineups"]))


def finished_ids(fixtures_body):
    return sorted(x["fixture"]["id"] for x in fixtures_body["response"] if x["fixture"]["status"]["short"] in base.FINISHED)


def fixtures_body(api, lid, y, rdir, fresh=False):
    f = rdir / "fixtures.json"
    if fresh:
        return api.get("/fixtures", {"league": lid, "season": y}, fresh=True)  # 1 call: picks up newly scheduled / finished fixtures
    if f.exists():
        return json.loads(f.read_text(encoding="utf-8"))
    return api.get("/fixtures", {"league": lid, "season": y})  # same params as the census step -> cache hit


def plan(a, api):
    d = Path(a.out_dir)
    manifest, ck = load_manifest(d), load_ckpt(d)
    rows, tot = [], {"onboarding": 0, "batches": 0, "finished_pending": 0}
    for lid, y, m in selection(a, manifest):
        rdir = d / "replay" / f"{lid}_{y}"
        body = fixtures_body(api, lid, y, rdir)
        onboarding = sum(1 for n in ("leagues.json", "teams.json") if not (rdir / n).exists())
        if body is None:
            onboarding += 1
            rows.append({"league": lid, "season": y, "onboarding": onboarding, "batches": None})
            continue
        done = set(ck.get(f"{lid}_{y}", {}).get("acquired_ids", []))
        pending = [i for i in finished_ids(body) if i not in done] if wants_batches(m, a.details) else []
        nb = math.ceil(len(pending) / a.batch_size)
        rows.append({"league": lid, "season": y, "name": m["name"], "onboarding": onboarding, "finished_pending": len(pending), "batches": nb})
        tot["onboarding"] += onboarding
        tot["batches"] += nb
        tot["finished_pending"] += len(pending)
    tot["total_calls"] = tot["onboarding"] + tot["batches"]
    tot["league_seasons"] = len(rows)
    (d / "replay").mkdir(parents=True, exist_ok=True)
    (d / "replay" / "plan.json").write_text(json.dumps({"totals": tot, "rows": rows}, indent=1), encoding="utf-8")
    print(json.dumps(tot))


def acquire(a, api):
    if not a.execute:
        print("dry-run: acquire writes nothing without --execute; use the `plan` step for the call budget")
        return
    d = Path(a.out_dir)
    manifest, ck = load_manifest(d), load_ckpt(d)
    for lid, y, m in selection(a, manifest):
        key = f"{lid}_{y}"
        rdir = d / "replay" / key
        (rdir / "batches").mkdir(parents=True, exist_ok=True)
        # onboarding payloads: written once, byte-for-byte API bodies
        for name, path, params in (("leagues.json", "/leagues", {"id": lid, "season": y}), ("teams.json", "/teams", {"league": lid, "season": y})):
            if not (rdir / name).exists():
                body = api.get(path, params)
                if body is not None:
                    (rdir / name).write_text(json.dumps(body, ensure_ascii=False), encoding="utf-8")
        body = fixtures_body(api, lid, y, rdir, fresh=a.refresh_fixtures)
        if body is None:
            continue
        if a.refresh_fixtures or not (rdir / "fixtures.json").exists():
            (rdir / "fixtures.json").write_text(json.dumps(body, ensure_ascii=False), encoding="utf-8")
        st = ck.setdefault(key, {"acquired_ids": [], "missing_ids": [], "batches": 0})
        if not wants_batches(m, a.details):
            continue
        done = set(st["acquired_ids"])
        pending = [i for i in finished_ids(body) if i not in done]
        for k in range(0, len(pending), a.batch_size):
            chunk = pending[k:k + a.batch_size]
            resp = api.get("/fixtures", {"ids": "-".join(str(i) for i in chunk)})
            if resp is None:
                continue
            got = {x["fixture"]["id"] for x in resp["response"]}
            st["batches"] += 1
            n = st["batches"]
            (rdir / "batches" / f"batch_{n:04d}.json").write_text(
                json.dumps({"ids": sorted(got), "requested": chunk, "fetched_at": datetime.now(timezone.utc).isoformat(), "body": resp}, ensure_ascii=False),
                encoding="utf-8")
            st["acquired_ids"] = sorted(set(st["acquired_ids"]) | got)
            st["missing_ids"] = sorted((set(st["missing_ids"]) | (set(chunk) - got)) - got)
            save_ckpt(d, ck)  # after EVERY batch: a stop at any point loses nothing
        save_ckpt(d, ck)
    print("acquire finished")


def canon(v):
    """Order-insensitive canonical form of an API list (events / lineups / players)."""
    return sorted(json.dumps(x, sort_keys=True, ensure_ascii=False) for x in v)


def renumber_subs(events):
    """Same rule as ReplayApiFootballClient::normalizeSubstitutions (the batch counter 'Substitution N' keeps counting across fixtures)."""
    n, out = {}, []
    for e in events:
        e = dict(e)
        if e.get("type") == "subst":
            t = e["team"]["id"]
            n[t] = n.get(t, 0) + 1
            e["detail"] = f"Substitution {n[t]}"
        out.append(e)
    return out


def verify(a, api):
    d = Path(a.out_dir)
    manifest = load_manifest(d)
    report = []
    for lid, y, m in selection(a, manifest):
        rdir = d / "replay" / f"{lid}_{y}"
        items = {}
        for f in sorted((rdir / "batches").glob("batch_*.json")):
            for it in json.loads(f.read_text(encoding="utf-8"))["body"]["response"]:
                items[it["fixture"]["id"]] = it
        # prefer fixtures that have players + events + lineups in the batch
        ids = [i for i, it in items.items() if it.get("players") and it.get("events") and it.get("lineups")][: a.singles]
        for fid in ids:
            row = {"league": lid, "season": y, "fixture": fid}
            for ep, key in (("/fixtures/events", "events"), ("/fixtures/lineups", "lineups"), ("/fixtures/players", "players")):
                body = api.get(ep, {"fixture": fid})
                if body is None:
                    continue
                single = body["response"]
                row[key] = {"equal": canon(single) == canon(items[fid][key]), "single_n": len(single), "batch_n": len(items[fid][key])}
                if key == "events":
                    row[key]["equal_after_substitution_renumbering"] = canon(single) == canon(renumber_subs(items[fid][key]))
            report.append(row)
    (d / "verify_report.json").write_text(json.dumps(report, indent=1), encoding="utf-8")
    print(json.dumps(report))


def derive(a, api):
    """Offline helper (no HTTP): leagues.json / teams.json reconstructed from cached responses, only where missing."""
    d = Path(a.out_dir)
    manifest = load_manifest(d)
    by_league = {}
    for f in d.glob("cache/leagues_*.json"):
        for item in json.loads(f.read_text(encoding="utf-8"))["body"]["response"]:
            by_league.setdefault(str(item["league"]["id"]), item)
    n = 0
    for lid, y, m in selection(a, manifest):
        rdir = d / "replay" / f"{lid}_{y}"
        rdir.mkdir(parents=True, exist_ok=True)
        body = fixtures_body(api, lid, y, rdir)
        if body is None or lid not in by_league:
            continue
        if not (rdir / "fixtures.json").exists():
            (rdir / "fixtures.json").write_text(json.dumps(body, ensure_ascii=False), encoding="utf-8")
        src = by_league[lid]
        cov = src["seasons"][0]["coverage"]
        dates = sorted(x["fixture"]["date"][:10] for x in body["response"])
        if not (rdir / "leagues.json").exists():
            (rdir / "leagues.json").write_text(json.dumps({"derived": True, "errors": [], "results": 1, "paging": {"current": 1, "total": 1}, "response": [
                {"league": src["league"], "country": src["country"],
                 "seasons": [{"year": y, "start": dates[0], "end": dates[-1], "current": y == 2026, "coverage": cov}]}]}, ensure_ascii=False), encoding="utf-8")
        if not (rdir / "teams.json").exists():
            teams = {}
            for x in body["response"]:
                for side in ("home", "away"):
                    t = x["teams"][side]
                    teams[t["id"]] = {"team": {"id": t["id"], "name": t["name"], "code": None, "country": src["country"]["name"], "founded": None, "national": False}, "venue": {}}
            (rdir / "teams.json").write_text(json.dumps({"derived": True, "errors": [], "results": len(teams), "paging": {"current": 1, "total": 1},
                                                          "response": list(teams.values())}, ensure_ascii=False), encoding="utf-8")
        n += 1
    print(f"derived league-seasons: {n}")


def main():
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("step", choices=["plan", "acquire", "derive", "verify"])
    p.add_argument("--execute", action="store_true", help="really call the API (default: dry run)")
    p.add_argument("--max-calls", type=int, default=0, help="cap on real HTTP requests of this run (default 0)")
    p.add_argument("--reserve", type=int, default=2000, help="stop if the daily remaining quota drops below this")
    p.add_argument("--out-dir", default=str(base.DEFAULT_DIR))
    p.add_argument("--scope", choices=["league_phase", "all"], default="league_phase", help="league_phase = 108 league-stage teams (34 leagues)")
    p.add_argument("--leagues", type=int, nargs="*", help="restrict to these API league ids")
    p.add_argument("--seasons", type=int, nargs="+", default=[2025, 2026])
    p.add_argument("--details", choices=["stats", "all"], default="stats", help="stats = batches only where statistics are covered")
    p.add_argument("--refresh-fixtures", action="store_true", help="acquire: re-download the fixture list (1 call per league-season) - for leagues with a partial calendar")
    p.add_argument("--singles", type=int, default=2, help="verify: fixtures to compare")
    p.add_argument("--batch-size", type=int, default=BATCH)
    a = p.parse_args()
    if not 1 <= a.batch_size <= BATCH:
        p.error("batch size must be 1..20")
    api = base.Api(a)
    try:
        {"plan": plan, "acquire": acquire, "derive": derive, "verify": verify}[a.step](a, api)
    except base.Abort as e:
        print("ABORTED (progress is checkpointed):", e)
    print(f"[{'EXECUTE' if a.execute else 'DRY-RUN'}] real_calls={api.calls} planned_uncached_calls={api.planned} remaining_day={api.remaining_day}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
