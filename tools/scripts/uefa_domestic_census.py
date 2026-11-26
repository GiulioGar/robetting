"""
Step 148 - census of the national leagues of the UEFA main-phase teams + API-Football batch probe.

READ-ONLY with respect to the Robetting database: nothing is written to MySQL, nothing is imported. The only side effects are
cache + report files under storage/app/imports/uefa_census (git-ignored, outside the application files).

Inputs (TSV exported once with the mysql CLI, see --help of each step):
  main_phase_teams.tsv       team_id, name, api_team_id, country_db, ucl, uel, uecl
  local_matches_by_team.tsv  team_id, slug, year_start, fin, with_stats
  competitions.tsv           id, slug, external_id
  probe_db_stats.tsv         (probe only) api_fixture_id, home/away corners, shots on target, fouls, yellows from our DB

Safety:
  * default is DRY-RUN: no HTTP request is sent unless --execute is passed; a dry run only prints how many calls WOULD be needed;
  * --max-calls caps the real HTTP requests of the run (every attempt, retries included, counts); --reserve stops the run when the
    shared daily quota (robetting:serve uses the same key) falls below that many remaining requests;
  * every response is cached on disk (cache hits cost nothing), every real request is appended to calls.jsonl (no credentials);
  * the key is read from .env (API_FOOTBALL_KEY) and never printed or written anywhere.

Usage (py -3 tools/scripts/uefa_domestic_census.py <step> [options]):
  census     GET /leagues?team=<id>&season=<y>  for the teams whose national league is not in the DB (1 call per team)
  fixtures   GET /fixtures?league=<id>&season=<y>  for every league found by `census` (1 call per league-season)
  probe      batch (/fixtures?ids=a-b-...) vs single (/fixtures/statistics?fixture=) comparison on a small sample (<= --max-calls)
  estimate   no HTTP: request budget for the optimized (batch of 20) and the traditional (one call per fixture) scenario
  classify   no HTTP: corrected league manifest (leagues_manifest.json): real calendar kind from the fixture dates, UEFA perimeter
             (league phase vs qualification playoff), proposed slug, partial-fixture-list flag. Step 149.
"""
import argparse
import csv
import hashlib
import json
import re
import sys
import time
import unicodedata
from collections import Counter, defaultdict
from datetime import datetime, timezone
from pathlib import Path

import requests

ROOT = Path(__file__).resolve().parents[2]
DEFAULT_DIR = ROOT / "storage" / "app" / "imports" / "uefa_census"
LOCAL_LEAGUE_SLUGS = {"serie-a", "premier-league", "la-liga", "bundesliga", "ligue-1", "hungary-nb-i"}
FINISHED = {"FT", "AET", "PEN"}
STAT_KEYS = {"Corner Kicks": "corners", "Shots on Goal": "sot", "Fouls": "fouls", "Yellow Cards": "yellows"}


class Abort(Exception):
    pass


def read_env(name):
    for line in (ROOT / ".env").read_text(encoding="utf-8", errors="ignore").splitlines():
        if line.startswith(name + "="):
            return line.split("=", 1)[1].strip().strip('"').strip("'")
    return None


class Api:
    """Cached, budgeted API-Football client. Never logs credentials."""

    def __init__(self, a):
        self.execute, self.max_calls, self.reserve = a.execute, a.max_calls, a.reserve
        self.dir = Path(a.out_dir)
        self.cache = self.dir / "cache"
        self.cache.mkdir(parents=True, exist_ok=True)
        self.calls = 0
        self.planned = 0
        self.remaining_day = None
        self.base = (read_env("API_FOOTBALL_BASE_URL") or "https://v3.football.api-sports.io").rstrip("/")
        self._key = read_env("API_FOOTBALL_KEY") if self.execute else None
        if self.execute and not self._key:
            raise Abort("API_FOOTBALL_KEY missing in .env")
        self.last = 0.0
        self.log = self.dir / "calls.jsonl"

    def _path(self, path, params):
        h = hashlib.sha1((path + json.dumps(sorted(params.items()))).encode()).hexdigest()[:16]
        return self.cache / (path.strip("/").replace("/", "_") + "_" + h + ".json")

    def get(self, path, params, fresh=False):
        """Returns the decoded JSON body, or None when the call is only planned (dry run). fresh=True ignores the cached copy."""
        cp = self._path(path, params)
        if cp.exists() and not fresh:
            return json.loads(cp.read_text(encoding="utf-8"))["body"]
        if not self.execute:
            self.planned += 1
            return None
        if self.calls >= self.max_calls:
            raise Abort(f"call cap reached ({self.max_calls})")
        if self.remaining_day is not None and self.remaining_day < self.reserve:
            raise Abort(f"daily quota reserve reached (remaining {self.remaining_day} < {self.reserve})")
        for attempt in range(3):
            wait = 0.5 - (time.time() - self.last)
            if wait > 0:
                time.sleep(wait)  # <= 120 requests/minute, well under the 300/min limit
            self.calls += 1
            self.last = time.time()
            t0 = time.time()
            try:
                r = requests.get(self.base + path, params=params, headers={"x-apisports-key": self._key}, timeout=45)
            except requests.RequestException as e:
                self._log(path, params, "EXC " + type(e).__name__, time.time() - t0, 0, None)
                if attempt == 2 or self.calls >= self.max_calls:
                    raise Abort("network error: " + type(e).__name__)
                continue
            el = time.time() - t0
            rem = r.headers.get("x-ratelimit-requests-remaining")
            self.remaining_day = int(rem) if rem and rem.isdigit() else self.remaining_day
            minute = r.headers.get("X-RateLimit-Remaining")
            if minute and minute.isdigit() and int(minute) <= 5:
                time.sleep(15)
            self._log(path, params, r.status_code, el, len(r.content), self.remaining_day)
            if r.status_code in (401, 403, 429):
                raise Abort(f"HTTP {r.status_code} (authorization/quota) - stopping")
            if r.status_code >= 500:
                if attempt == 2:
                    raise Abort(f"HTTP {r.status_code}")
                continue
            body = r.json()
            errs = body.get("errors")
            if errs:
                raise Abort("API errors: " + json.dumps(errs)[:200])
            cp.write_text(json.dumps({"path": path, "params": params, "fetched_at": datetime.now(timezone.utc).isoformat(),
                                      "elapsed_s": round(el, 2), "bytes": len(r.content), "body": body}), encoding="utf-8")
            return body
        raise Abort("unreachable")

    def _log(self, path, params, status, el, size, remaining):
        with self.log.open("a", encoding="utf-8") as f:
            f.write(json.dumps({"ts": datetime.now(timezone.utc).isoformat(timespec="seconds"), "path": path, "params": params,
                                "status": status, "elapsed_s": round(el, 2), "bytes": size, "remaining_day": remaining}) + "\n")


def tsv(path):
    with open(path, encoding="utf-8", newline="") as f:
        return list(csv.DictReader(f, delimiter="\t"))


def load_local(d):
    teams = tsv(d / "main_phase_teams.tsv")
    comps = {r["slug"]: r["external_id"] for r in tsv(d / "competitions.tsv")}
    loc = defaultdict(lambda: defaultdict(lambda: [0, 0]))  # team -> (slug, year) -> [fin, with_stats]
    for r in tsv(d / "local_matches_by_team.tsv"):
        if r["slug"] in LOCAL_LEAGUE_SLUGS:
            loc[r["team_id"]][(r["slug"], int(r["year_start"]))] = [int(r["fin"]), int(r["with_stats"])]
    return teams, comps, loc


def census(a, api):
    d = Path(a.out_dir)
    teams, comps, loc = load_local(d)
    rows, leagues = [], {}
    for t in teams:
        local = loc.get(t["team_id"])
        if local:
            slug = sorted({k[0] for k in local})[0]
            rows.append({**base_row(t), "source": "local", "league_id": comps.get(slug), "league_name": slug, "country": t["country_db"],
                         "api_season": 2026, "status": "local", "n_candidates": 1, "fin_2026": local.get((slug, 2026), [0, 0])[0],
                         "fin_2025": local.get((slug, 2025), [0, 0])[0]})
            continue
        res = None
        for season in (2026, 2025):  # 2025 only if the league has no 2026 season yet
            body = api.get("/leagues", {"team": t["api_team_id"], "season": season})
            if body is None:
                break
            cands = [x for x in body.get("response", []) if x["league"]["type"] == "League" and x["country"]["name"] != "World"]
            if cands:
                res = (season, cands)
                break
        if res is None:
            rows.append({**base_row(t), "source": "api", "status": "unresolved" if api.execute else "pending", "n_candidates": 0})
            continue
        season, cands = res
        main = cands[0]
        s = next((x for x in main["seasons"] if x["year"] == season), main["seasons"][0])
        rows.append({**base_row(t), "source": "api", "league_id": main["league"]["id"], "league_name": main["league"]["name"],
                     "country": main["country"]["name"], "api_season": s["year"], "season_start": s["start"], "season_end": s["end"],
                     "calendar_year": s["start"][:4] == s["end"][:4], "n_candidates": len(cands),
                     "status": "ok" if len(cands) == 1 else "ambiguous",
                     "candidates": "|".join(f'{c["league"]["id"]}:{c["league"]["name"]}' for c in cands) if len(cands) > 1 else "",
                     "cov_stats": s["coverage"]["fixtures"]["statistics_fixtures"], "cov_events": s["coverage"]["fixtures"]["events"],
                     "cov_lineups": s["coverage"]["fixtures"]["lineups"], "cov_players": s["coverage"]["fixtures"]["statistics_players"]})
        L = leagues.setdefault(main["league"]["id"], {"name": main["league"]["name"], "country": main["country"]["name"], "teams": 0,
                                                       "api_season": s["year"], "calendar_year": s["start"][:4] == s["end"][:4],
                                                       "cov_stats": s["coverage"]["fixtures"]["statistics_fixtures"],
                                                       "cov_events": s["coverage"]["fixtures"]["events"],
                                                       "cov_lineups": s["coverage"]["fixtures"]["lineups"],
                                                       "cov_players": s["coverage"]["fixtures"]["statistics_players"]})
        L["teams"] += 1
    write_csv(d / "census_teams.csv", rows)
    (d / "census_leagues.json").write_text(json.dumps(leagues, indent=1, ensure_ascii=False), encoding="utf-8")
    c = Counter(r["status"] for r in rows)
    print(f"teams={len(rows)} status={dict(c)} leagues_found={len(leagues)}")


def base_row(t):
    return {"team_id": t["team_id"], "name": t["name"], "api_team_id": t["api_team_id"]}


def write_csv(path, rows):
    keys = []
    for r in rows:
        for k in r:
            if k not in keys:
                keys.append(k)
    with open(path, "w", encoding="utf-8", newline="") as f:
        w = csv.DictWriter(f, fieldnames=keys)
        w.writeheader()
        w.writerows(rows)


def fixtures(a, api):
    d = Path(a.out_dir)
    leagues = json.loads((d / "census_leagues.json").read_text(encoding="utf-8"))
    teams = {r["api_team_id"] for r in tsv(d / "main_phase_teams.tsv")}
    out = {}
    for lid, L in leagues.items():
        for season in a.seasons:
            if season != L["api_season"] and not (season == L["api_season"] - 1):
                continue
            body = api.get("/fixtures", {"league": lid, "season": season})
            if body is None:
                continue
            fx = body.get("response", [])
            fin = [f for f in fx if f["fixture"]["status"]["short"] in FINISHED]
            sel = [f for f in fin if str(f["teams"]["home"]["id"]) in teams or str(f["teams"]["away"]["id"]) in teams]
            out[f"{lid}:{season}"] = {"league": L["name"], "country": L["country"], "season": season, "total": len(fx), "finished": len(fin),
                                     "finished_involving_uefa_teams": len(sel), "cov_stats": L["cov_stats"], "cov_events": L["cov_events"],
                                     "cov_lineups": L["cov_lineups"], "cov_players": L["cov_players"],
                                     "finished_ids": [f["fixture"]["id"] for f in fin], "uefa_ids": [f["fixture"]["id"] for f in sel]}
    (d / "census_fixtures.json").write_text(json.dumps(out), encoding="utf-8")
    print(f"league-seasons={len(out)} finished={sum(v['finished'] for v in out.values())}")


def team_stats(item):
    """{api_team_id: {corners, sot, fouls, yellows, _keys}} from a statistics array (team + [{type,value}])."""
    r = {}
    for e in item or []:
        vals = {s["type"]: s["value"] for s in e.get("statistics", [])}
        r[e["team"]["id"]] = {**{n: vals.get(k, "ABSENT") for k, n in STAT_KEYS.items()}, "_keys": sorted(vals)}
    return r


def probe(a, api):
    d = Path(a.out_dir)
    db = {int(r["api_fixture_id"]): r for r in tsv(d / "probe_db_stats.tsv")}
    fxs = json.loads((d / "census_fixtures.json").read_text(encoding="utf-8")) if (d / "census_fixtures.json").exists() else {}
    cov_t = [v for v in fxs.values() if v["cov_stats"] and v["finished"] >= 20]
    cov_f = [v for v in fxs.values() if not v["cov_stats"] and v["finished"] >= 5]
    cov_t.sort(key=lambda v: -v["finished"])
    batches = [("db_top5", list(db)[:20]), ("api_cov_true", (cov_t[0]["finished_ids"][-20:] if cov_t else [])),
               ("api_cov_false", (cov_f[0]["finished_ids"][-5:] if cov_f else []))]
    report = []
    for name, ids in batches:
        if not ids:
            report.append({"batch": name, "skipped": "no sample"})
            continue
        t0 = time.time()
        body = api.get("/fixtures", {"ids": "-".join(str(i) for i in ids)})
        if body is None:
            continue
        resp = body.get("response", [])
        got = {x["fixture"]["id"]: x for x in resp}
        rep = {"batch": name, "requested": len(ids), "returned": len(resp), "ids_match": sorted(got) == sorted(ids),
               "with_statistics": sum(bool(x.get("statistics")) for x in resp), "with_events": sum(bool(x.get("events")) for x in resp),
               "with_lineups": sum(bool(x.get("lineups")) for x in resp), "with_players": sum(bool(x.get("players")) for x in resp),
               "league": sorted({x["league"]["name"] for x in resp}), "singles": []}
        cache = api._path("/fixtures", {"ids": "-".join(str(i) for i in ids)})
        meta = json.loads(cache.read_text(encoding="utf-8"))
        rep["bytes"], rep["elapsed_s"] = meta["bytes"], meta["elapsed_s"]
        for fid in ids[: a.singles]:
            single = api.get("/fixtures/statistics", {"fixture": fid})
            if single is None:
                continue
            bs, ss = team_stats(got.get(fid, {}).get("statistics")), team_stats(single.get("response"))
            row = {"fixture": fid, "teams_batch": len(bs), "teams_single": len(ss), "batch_equals_single": bs == ss,
                   "batch_keys": sorted({k for v in bs.values() for k in v["_keys"]}) if bs else [],
                   "values_single": {str(k): {n: v[n] for n in STAT_KEYS.values()} for k, v in ss.items()}}
            if fid in db:
                r = db[fid]
                row["db_values"] = {n: [r[f"home_{n}"], r[f"away_{n}"]] for n in STAT_KEYS.values()}
                home = got[fid]["teams"]["home"]["id"]
                away = got[fid]["teams"]["away"]["id"]
                row["db_equals_api"] = all(str(bs.get(home, {}).get(n)) == str(r[f"home_{n}"]) and str(bs.get(away, {}).get(n)) == str(r[f"away_{n}"])
                                           for n in STAT_KEYS.values())
            rep["singles"].append(row)
        report.append(rep)
    (d / "probe_report.json").write_text(json.dumps(report, indent=1), encoding="utf-8")
    print(json.dumps([{k: v for k, v in r.items() if k != "singles"} | {"singles_checked": len(r.get("singles", [])),
                      "singles_equal": sum(s["batch_equals_single"] for s in r.get("singles", []))} for r in report], default=str))


def estimate(a, api):
    d = Path(a.out_dir)
    fx = json.loads((d / "census_fixtures.json").read_text(encoding="utf-8"))
    rows, tot = [], Counter()
    for k, v in sorted(fx.items()):
        onboard = 3  # league + teams + fixtures with robetting:sync-additional-competition
        for scope, n in (("whole_league", v["finished"]), ("uefa_teams_only", v["finished_involving_uefa_teams"])):
            cov = n if v["cov_stats"] else 0
            rows.append({"key": k, "league": v["league"], "country": v["country"], "season": v["season"], "scope": scope, "finished": n,
                         "stats_declared": v["cov_stats"], "onboarding_calls": onboard,
                         "traditional_stats_only": onboard + cov, "traditional_full_4x": onboard + 4 * cov,
                         "batch20_all_details": onboard + -(-cov // 20)})
            for f in ("onboarding_calls", "traditional_stats_only", "traditional_full_4x", "batch20_all_details", "finished"):
                tot[(scope, v["season"], f)] += rows[-1][f]
    write_csv(d / "estimate_by_league.csv", rows)
    summary = defaultdict(dict)
    for (scope, season, f), n in sorted(tot.items()):
        summary[f"{scope}/{season}"][f] = n
    (d / "estimate_summary.json").write_text(json.dumps(summary, indent=1), encoding="utf-8")
    print(json.dumps(summary))


def slugify(text):
    t = unicodedata.normalize("NFKD", text).encode("ascii", "ignore").decode()
    return re.sub(r"[^a-z0-9]+", "-", t.lower()).strip("-")


def classify(a, api):
    """Corrected manifest. The calendar kind comes from the real fixture dates of BOTH seasons, never from season=YYYY alone."""
    d = Path(a.out_dir)
    teams = list(csv.DictReader(open(d / "census_teams.csv", encoding="utf-8")))
    league_stage = {r["team_id"] for r in tsv(d / "league_stage_ids.tsv")}
    fx = {}
    for f in d.glob("cache/fixtures_*.json"):
        c = json.loads(f.read_text(encoding="utf-8"))
        if "league" not in c["params"]:
            continue
        items = c["body"]["response"]
        dates = sorted(x["fixture"]["date"][:10] for x in items)
        fin = [x for x in items if x["fixture"]["status"]["short"] in FINISHED]
        fx[(str(c["params"]["league"]), int(c["params"]["season"]))] = {
            "first": dates[0], "last": dates[-1], "total": len(items), "finished": len(fin),
            "name": items[0]["league"]["name"], "country": items[0]["league"]["country"]}
    census = json.loads((d / "census_leagues.json").read_text(encoding="utf-8"))
    out = {}
    for lid, L in census.items():
        in_scope = [t for t in teams if t["source"] == "api" and str(t["league_id"]) == lid]
        n_ls = sum(t["team_id"] in league_stage for t in in_scope)
        seasons = {}
        for y in (2025, 2026):
            v = fx.get((lid, y))
            if v:
                seasons[y] = v
        single_year = all(v["first"][:4] == v["last"][:4] for v in seasons.values())
        kind = "calendar_year" if single_year else "split_year"
        s26, s25 = seasons.get(2026), seasons.get(2025)
        out[lid] = {
            "league_id": int(lid), "name": L["name"], "country": L["country"], "slug": slugify(f'{L["country"]}-{L["name"]}'),
            "kind": kind, "teams_in_scope": len(in_scope), "teams_league_phase": n_ls, "perimeter": "league_phase" if n_ls else "qualification_playoff_only",
            "partial_fixture_list_2026": bool(s26 and s25 and s26["total"] < 0.85 * s25["total"]),
            "coverage": {"statistics": L["cov_stats"], "events": L["cov_events"], "lineups": L["cov_lineups"], "players": L["cov_players"]},
            "seasons": {str(y): v for y, v in seasons.items()}}
    (d / "leagues_manifest.json").write_text(json.dumps(out, indent=1, ensure_ascii=False), encoding="utf-8")
    kinds = Counter(v["kind"] for v in out.values())
    print(f"leagues={len(out)} kinds={dict(kinds)} league_phase_leagues={sum(v['perimeter']=='league_phase' for v in out.values())} "
          f"partial_2026={sum(v['partial_fixture_list_2026'] for v in out.values())}")


def main():
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("step", choices=["census", "fixtures", "probe", "estimate", "classify"])
    p.add_argument("--execute", action="store_true", help="really call the API (default: dry run, no request)")
    p.add_argument("--max-calls", type=int, default=0, help="cap on real HTTP requests of this run (default 0)")
    p.add_argument("--reserve", type=int, default=2000, help="stop if the daily remaining quota drops below this")
    p.add_argument("--out-dir", default=str(DEFAULT_DIR))
    p.add_argument("--seasons", type=int, nargs="+", default=[2026, 2025], help="fixtures step: API season years")
    p.add_argument("--singles", type=int, default=3, help="probe: single /fixtures/statistics calls per batch")
    a = p.parse_args()
    api = Api(a)
    try:
        {"census": census, "fixtures": fixtures, "probe": probe, "estimate": estimate, "classify": classify}[a.step](a, api)
    except Abort as e:
        print("ABORTED:", e)
    mode = "EXECUTE" if a.execute else "DRY-RUN"
    print(f"[{mode}] real_calls={api.calls} planned_uncached_calls={api.planned} remaining_day={api.remaining_day}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
