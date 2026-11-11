"""
Step 118 — CARTELLINI GIALLI v1: NULL/0 data rule + a distribution that admits under-dispersion, offline only.

Starts from yellows_experiment.py (same features FEATS_C = yellows model C: yellows history + fouls history, same window/league-mean definitions via
corner_experiment.window_stats, same Poisson fit / standardisation / alpha = 1.0, no new feature, no tuning) and adds:

1. A per-match yellow-card STATE rule (the database is never modified; evidence comes from a read-only export, see tools/scripts/yellows_export118.sql):
     recorded      both yellow values explicit (0 included) and no established contradiction
     inferred_zero both NULL AND statistics payload present AND the payload key "Yellow Cards" is an explicit null for both teams AND fouls present
                   for both teams (other statistics valid) AND events acquired (events_fetched_at set, >=1 event) AND zero yellow events attributable to
                   a player (staff yellow events, i.e. without player id, are NOT counted as player yellows and are reported separately) AND no
                   contradiction in the player statistics when they exist (cards_yellow sum 0)                                   -> read as 0-0
     disputed      explicit values with an established contradiction: total 0 with >=1 player-attributable yellow event, total 0 with player-statistics
                   yellows > 0, or player-attributable yellow events > the statistics total
     missing       everything else (no statistics row, a single NULL side, both NULL without sufficient evidence, e.g. match 9017)
   Only recorded + inferred_zero matches are valid yellow observations: as targets AND inside the historical windows / league means (consistently).
2. A second distribution for the SAME fitted mean: Binomial(N, mu/N), variance mu*(1-mu/N) < mu (under-dispersion), valid pmf on 0..N, mu < N guaranteed.
   N is ONE integer per side, chosen on the TRAINING rows only by maximum likelihood over N in [max(y_train, ceil(max mu_train)+1), 60] (N = 60 is
   practically the Poisson limit and is reported). Means are NOT refitted. Never a quasi-Poisson.

Four configurations per side, all evaluated on the SAME corrected test sample (recorded + inferred_zero rows of the test season):
   old_P  : Step 113 data rule (NULL = missing everywhere: training rows, windows, league means) + Poisson
   old_B  : same data + Binomial
   new_P  : corrected rule + Poisson            (effect of the data correction  = new_P - old_P)
   new_B  : corrected rule + Binomial           (effect of the distribution     = new_B - new_P; total = new_B - old_P)
plus the A baseline (per competition and side mean of the corrected train rows, Poisson) for context.

Splits: dev  = train 2024/25 -> test 2025/26 ; diagnostic (already examined, not independent) = train 2024/25+2025/26 -> test 2026/27.

Usage: py -3 tools/scripts/yellows_v1_experiment.py --matches-tsv M118.tsv --competitions-tsv C.tsv --out R.json
"""
import argparse
import bisect
import csv
import json
import math
import time
from collections import Counter, defaultdict

import numpy as np
from scipy.stats import binom

import corner_experiment as ce
import corner_joint as cj
import sot_experiment as se
import yellows_experiment as ye

ALPHA = 1.0
LINES = ye.LINES
Y_MAX = ye.Y_MAX
N_MAX = 60
FEATS = ye.FEATS_C


def _f(v):
    return None if v in ('', 'NULL', None) else float(v)


def load(path):
    out = []
    with open(path, newline='', encoding='utf-8-sig') as f:
        for r in csv.DictReader(f, delimiter='\t'):
            out.append({'id': int(r['id']), 'ko': r['kickoff_at'], 'comp': int(r['competition_id']), 'season': int(r['season_id']),
                        'year': int(r['year_start']), 'home': int(r['home_team_id']), 'away': int(r['away_team_id']),
                        'fl': (_f(r['home_fouls']), _f(r['away_fouls'])), 'yc': (_f(r['home_yellow_cards']), _f(r['away_yellow_cards'])),
                        'raw_present': r['raw_present'] == '1', 'raw_null': (r['raw_home_null'] == '1', r['raw_away_null'] == '1'),
                        'events_fetched': r['events_fetched'] == '1', 'n_events': int(r['n_events']), 'yel_player': int(r['yel_player_ev']),
                        'yel_staff': int(r['yel_staff_ev']), 'pl_rows': int(r['pl_rows']), 'pl_yellow': _f(r['pl_yellow'])})
    return sorted(out, key=lambda m: (m['ko'], m['id']))


def classify(m):
    """-> state in {'recorded', 'inferred_zero', 'disputed', 'missing'} (see module docstring)."""
    hy, ay = m['yc']
    if hy is not None and ay is not None:
        total = hy + ay
        if m['events_fetched'] and total == 0 and m['yel_player'] >= 1:
            return 'disputed'
        if total == 0 and m['pl_rows'] > 0 and (m['pl_yellow'] or 0) > 0:
            return 'disputed'
        if m['events_fetched'] and m['yel_player'] > total:
            return 'disputed'
        return 'recorded'
    if hy is None and ay is None:
        if (m['raw_present'] and all(m['raw_null']) and all(v is not None for v in m['fl']) and m['events_fetched'] and m['n_events'] > 0
                and m['yel_player'] == 0 and (m['pl_rows'] == 0 or (m['pl_yellow'] or 0) == 0)):
            return 'inferred_zero'
    return 'missing'


def yellow_value(m, rule):
    """(home, away) yellows of a match under a data rule, or None when the match is not a valid yellow observation."""
    if rule == 'old':
        return m['yc'] if all(v is not None for v in m['yc']) else None
    st = m['state']
    if st == 'recorded':
        return m['yc']
    if st == 'inferred_zero':
        return (0.0, 0.0)
    return None


def features(matches, rule, core_ids):
    """id -> feature vector (FEATS order) for every core-league match, windows/league means built ONLY from valid observations of `rule`."""
    team, league = defaultdict(list), defaultdict(list)
    for m in matches:
        yv, okf = yellow_value(m, rule), all(v is not None for v in m['fl'])
        for tid, i in ((m['home'], 0), (m['away'], 1)):
            team[tid].append({'ko': m['ko'], 'yf': yv[i] if yv else None, 'ya': yv[1 - i] if yv else None,
                              'ff': m['fl'][i] if okf else None, 'fa': m['fl'][1 - i] if okf else None})
        if yv:
            league[(m['comp'], m['season'])].append((m['ko'], yv[0], yv[1]))
    kos = {t: [e['ko'] for e in es] for t, es in team.items()}
    lg_ko = {k: [r[0] for r in v] for k, v in league.items()}
    lg_cum = {k: (np.concatenate([[0], np.cumsum([r[1] for r in v])]), np.concatenate([[0], np.cumsum([r[2] for r in v])])) for k, v in league.items()}
    out = {}
    for m in matches:
        if m['comp'] not in core_ids:
            continue
        f = {}
        for side, tid in (('h', m['home']), ('a', m['away'])):
            for n in ye.WINDOWS:
                f[f'{side}_yf{n}'], f[f'{side}_ya{n}'], f[f'{side}_ny{n}'] = ce.window_stats(team[tid], kos[tid], m['ko'], n, fkey='yf', akey='ya')
                f[f'{side}_ff{n}'], f[f'{side}_fa{n}'], _ = ce.window_stats(team[tid], kos[tid], m['ko'], n, fkey='ff', akey='fa')
        key = (m['comp'], m['season'])
        i = bisect.bisect_left(lg_ko.get(key, []), m['ko'])
        f['lg_n'] = i
        f['lg_home'] = float(lg_cum[key][0][i]) / i if i else None
        f['lg_away'] = float(lg_cum[key][1][i]) / i if i else None
        out[m['id']] = [np.nan if f[k] is None else float(f[k]) for k in FEATS]
    return out


def binom_pmf(mu, N, kmax=Y_MAX):
    return binom.pmf(np.arange(kmax + 1)[None, :], N, (np.asarray(mu) / N)[:, None])


def fit_N(y, mu):
    """Integer N maximising the TRAIN binomial log-likelihood for fixed means mu (Poisson limit = N_MAX)."""
    lo = int(max(y.max(), math.ceil(mu.max()) + 1))
    grid = list(range(lo, N_MAX + 1))
    ll = {N: float(binom.logpmf(y, N, mu / N).mean()) for N in grid}
    best = max(ll, key=ll.get)
    return best, ll[best], {'grid_min': lo, 'grid_max': N_MAX, 'train_ll_at_N': {str(k): ll[k] for k in (best, grid[0], grid[-1])}}


def prep(X, tr):
    med = np.nanmedian(X[tr], axis=0)
    Xi = np.where(np.isnan(X), med, X)
    mean, sd = Xi[tr].mean(axis=0), Xi[tr].std(axis=0)
    sd[sd == 0] = 1.0
    return (Xi - mean) / sd


def evaluate(rows, comp_names, train_years, test_years, xs, y_old, y_new, valid_old, valid_new):
    """rows: candidate core-league rows (arrays aligned); xs = {'old': X, 'new': X}; y_*: dict side -> array (nan = invalid)."""
    year = np.array([r['year'] for r in rows])
    comp = np.array([r['comp'] for r in rows])
    in_tr, in_te = np.isin(year, train_years), np.isin(year, test_years)
    te = in_te & valid_new                                           # corrected test sample, shared by every configuration
    out = {'train_years': list(train_years), 'test_years': list(test_years), 'n_test': int(te.sum()),
           'n_train_old_rule': int((in_tr & valid_old).sum()), 'n_train_new_rule': int((in_tr & valid_new).sum()),
           'test_rows_not_valid_under_old_rule': int((te & ~valid_old).sum()), 'sides': {}}
    for side in ('home', 'away'):
        yt = y_new[side][te]
        pm, info = {}, {}
        for rule, valid, y in (('old', valid_old, y_old[side]), ('new', valid_new, y_new[side])):
            tr = in_tr & valid
            Z = prep(xs[rule], tr)
            w, b = ye.fit_poisson(Z[tr], y[tr], ALPHA)
            mu = np.exp(Z @ w + b)
            N, ll, ninfo = fit_N(y[tr], mu[tr])
            pm[f'{rule}_P'] = (ye.pois_pmf(mu[te]), mu[te])
            pm[f'{rule}_B'] = (binom_pmf(mu[te], N), mu[te])
            info[f'{rule}_B'] = {'N': N, 'implied_var_to_mean_at_mean': float(1 - (mu[tr].mean() / N)), 'n_train': int(tr.sum()), **ninfo,
                                 'N_at_upper_bound': bool(N >= N_MAX)}
            info[f'{rule}_P'] = {'n_train': int(tr.sum()), 'train_pearson': float(np.mean((y[tr] - mu[tr]) ** 2 / mu[tr]))}
            if rule == 'new':
                base = np.zeros(len(rows))
                for c in np.unique(comp):
                    sel = comp == c
                    base[sel] = y[tr & sel].mean() if (tr & sel).any() else y[tr].mean()
                pm['new_A'] = (ye.pois_pmf(base[te]), base[te])
        res = {k: se.summarize(v[0], yt) for k, v in pm.items()}
        side_out = {'fit': info}
        for k in pm:
            within = {comp_names[int(c)]: ce.corr(res[k]['mu'][comp[te] == c], yt[comp[te] == c]) for c in np.unique(comp[te])}
            mu_k = pm[k][1]
            pmf = pm[k][0]
            var = pmf @ (np.arange(pmf.shape[1]) ** 2) - res[k]['mu'] ** 2
            side_out[k] = {**se.strip(res[k]), 'pred_cond_var_mean': float(var.mean()), 'obs_mean_sq_resid': float(((yt - res[k]['mu']) ** 2).mean()),
                           'pearson_mean': float(np.mean((yt - res[k]['mu']) ** 2 / np.maximum(var, 1e-9))), 'corr_within_competition': within,
                           'mean_corr_within_competition': float(np.nanmean(list(within.values())))}

        def delta(a_, b_):
            d = res[a_]['logloss_each'] - res[b_]['logloss_each']
            o = {'logloss': {'mean': float(d.mean()), 'ci95': cj.paired_ci(d), 'first_better_share': float((d < 0).mean())},
                 'mae': float(res[a_]['mae'] - res[b_]['mae']), 'over': {}}
            for t in LINES:
                yo = (yt > t).astype(float)
                ll = lambda p: -(yo * np.log(p) + (1 - yo) * np.log(1 - p))
                pa_, pb_ = res[a_]['over_p'][str(t)], res[b_]['over_p'][str(t)]
                dl, db = ll(pa_) - ll(pb_), (pa_ - yo) ** 2 - (pb_ - yo) ** 2
                o['over'][str(t)] = {'logloss': {'mean': float(dl.mean()), 'ci95': cj.paired_ci(dl)}, 'brier': {'mean': float(db.mean()), 'ci95': cj.paired_ci(db)}}
            return o

        side_out['delta'] = {'data_effect_newP_minus_oldP': delta('new_P', 'old_P'), 'data_effect_newB_minus_oldB': delta('new_B', 'old_B'),
                             'distribution_effect_newB_minus_newP': delta('new_B', 'new_P'), 'distribution_effect_oldB_minus_oldP': delta('old_B', 'old_P'),
                             'total_newB_minus_oldP': delta('new_B', 'old_P'), 'newP_minus_A': delta('new_P', 'new_A')}
        side_out['by_competition'] = {}
        for c in np.unique(comp[te]):
            s = comp[te] == c
            side_out['by_competition'][comp_names[int(c)]] = {
                'n': int(s.sum()), 'obs_mean': float(yt[s].mean()), 'obs_var': float(yt[s].var()),
                **{f'logloss_{k}': float(res[k]['logloss_each'][s].mean()) for k in pm}, **{f'pred_mean_{k}': float(res[k]['mu'][s].mean()) for k in pm}}
        out['sides'][side] = side_out
    return out


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--matches-tsv', required=True)
    ap.add_argument('--competitions-tsv', required=True)
    ap.add_argument('--out', required=True)
    a = ap.parse_args()
    t0 = time.perf_counter()
    with open(a.competitions_tsv, newline='', encoding='utf-8-sig') as f:
        comps = {int(r['id']): r['slug'] for r in csv.DictReader(f, delimiter='\t')}
    core_ids = {i for i, s in comps.items() if s in ce.CORE_SLUGS}
    matches = load(a.matches_tsv)
    for m in matches:
        m['state'] = classify(m)

    counts = {'core_leagues': defaultdict(Counter), 'all_competitions': defaultdict(Counter)}
    staff = defaultdict(int)
    for m in matches:
        counts['all_competitions'][str(m['year'])][m['state']] += 1
        if m['comp'] in core_ids:
            counts['core_leagues'][str(m['year'])][m['state']] += 1
            if m['state'] == 'inferred_zero' and m['yel_staff'] > 0:
                staff[str(m['year'])] += 1
    listed = {str(y): sorted(m['id'] for m in matches if m['comp'] in core_ids and m['year'] == y and m['state'] in ('disputed',) or
                             (m['comp'] in core_ids and m['year'] == y and m['state'] == 'missing' and m['yc'] != (None, None)))[:40] for y in (2024, 2025, 2026)}
    both_null_missing = {str(y): sorted(m['id'] for m in matches if m['comp'] in core_ids and m['year'] == y and m['state'] == 'missing' and m['yc'] == (None, None))
                         for y in (2024, 2025, 2026)}

    feats = {r: features(matches, r, core_ids) for r in ('old', 'new')}
    cand = [m for m in matches if m['comp'] in core_ids and m['year'] in (2024, 2025, 2026) and m['id'] in feats['new']]
    xs = {r: np.array([feats[r][m['id']] for m in cand]) for r in ('old', 'new')}
    y_old = {s: np.array([(yellow_value(m, 'old') or (np.nan, np.nan))[i] for m in cand], float) for i, s in enumerate(('home', 'away'))}
    y_new = {s: np.array([(yellow_value(m, 'new') or (np.nan, np.nan))[i] for m in cand], float) for i, s in enumerate(('home', 'away'))}
    valid_old, valid_new = ~np.isnan(y_old['home']), ~np.isnan(y_new['home'])
    rows = [{'year': m['year'], 'comp': m['comp']} for m in cand]

    res = {'state_counts': {k: {y: dict(c) for y, c in v.items()} for k, v in counts.items()},
           'inferred_zero_with_staff_yellow_events': dict(staff), 'core_disputed_or_one_side_null_ids_first40': listed,
           'core_both_null_but_missing_ids': both_null_missing,
           'dev_2025_26': evaluate(rows, comps, (2024,), (2025,), xs, y_old, y_new, valid_old, valid_new),
           'diagnostic_2026_27_already_examined': evaluate(rows, comps, (2024, 2025), (2026,), xs, y_old, y_new, valid_old, valid_new)}
    res['seconds'] = round(time.perf_counter() - t0, 1)
    with open(a.out, 'w', encoding='utf-8') as f:
        json.dump(res, f, indent=1)
    print(json.dumps({'counts_core': res['state_counts']['core_leagues'], 'seconds': res['seconds']}))


if __name__ == '__main__':
    main()
