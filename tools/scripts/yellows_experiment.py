"""
Step 113 — first predictive experiment for YELLOW CARDS received by home / away, offline only.

Reuses the FOULS / SoT experiment machinery (corner_experiment.window_stats, sot_experiment.summarize / nb_pmf_matrix-style helpers, corner_joint.paired_ci);
nothing in Laravel, the DB or the other models is touched. Input: read-only matches TSV (same columns as the fouls export + home_yellow_cards,
away_yellow_cards) + the competitions TSV. Matches of 2026/27 are dropped at load time: they are never used here (history, training or test).

Point-in-time features (last 5 / 10 finished matches of the team in ANY competition strictly before kickoff; averages over the window matches WITH valid
data for that metric, NaN when none, explicit counts):
  B  yellows : per team yf (yellows received), ya (yellows received by the opponents in the team's previous matches = "provoked"), windows 5 and 10,
               valid-match counts ny5 / ny10, + competition-season mean of home / away yellows before kickoff and its count      -> 15 features
  C  B + fouls: per team ff (fouls committed), fa (fouls suffered) windows 5 and 10 (4 more per team, no counts)                  -> 23 features
Yellow cards NULL = missing (never 0); a real 0 is kept. A match contributes to the yellow windows only when BOTH teams' yellows are present, to the
fouls windows only when BOTH teams' fouls are present. Target rows: both yellows present. The fouls of the match to predict are never used.
The FOULS NB model is NOT an input; only the raw historical fouls averages.

Models (home and away separately; train = 2024/25 ONLY, test = 2025/26):
  A  baseline : per competition and side mean of the train yellows, Poisson.
  B, C        : Poisson, log link, L2 penalty `alpha` on STANDARDISED features (0.5*alpha*||w||^2 added to the MEAN NLL), train median imputation.
alpha is chosen ONCE per side, SHARED by B and C, from {0.01, 0.1, 1.0} on a chronological split inside the train set (first 70% fit, last 30% score,
criterion = sum of the B and C validation NLL); the models are then refitted on the whole train set. The test set selects nothing.

Step 114 (--validate): independent check. Same features, alpha FIXED to 1.0 (Step 113 choice), train = 2024/25 + 2025/26, test = 2026/27 evaluated once.
Three samples are reported side by side, nothing is tuned on any of them:
  as_recorded      : yellows NULL = missing (dropped as target, skipped in windows), recorded zeros kept (incl. the 9 both-zero matches of 2026/27)
  excl_suspect_0   : as_recorded without the both-zero matches of 2026/27 (target rows only; their cards still enter later histories as recorded)
  null_as_zero     : sensitivity ONLY: a match whose yellows are NULL for BOTH teams but which has fouls recorded is read as 0-0 (evidence: Step 114 audit of
                     events / player statistics), in targets, histories and training

Usage: py -3 tools/scripts/yellows_experiment.py --matches-tsv M.tsv --competitions-tsv C.tsv --out R.json [--validate]
"""
import argparse
import bisect
import csv
import json
import math
import time
from collections import defaultdict

import numpy as np
from scipy.optimize import minimize
from scipy.special import gammaln
from scipy.stats import poisson, rankdata

import corner_experiment as ce
import corner_joint as cj
import sot_experiment as se

TRAIN_YEAR, TEST_YEAR = 2024, 2025
ALPHAS = (0.01, 0.1, 1.0)
LINES = (1.5, 2.5, 3.5)
Y_MAX = 15
WINDOWS = (5, 10)
YF = [f'{s}_{k}' for s in ('h', 'a') for k in ('yf5', 'ya5', 'ny5', 'yf10', 'ya10', 'ny10')] + ['lg_home', 'lg_away', 'lg_n']
FF = [f'{s}_{k}' for s in ('h', 'a') for k in ('ff5', 'fa5', 'ff10', 'fa10')]
FEATS_B, FEATS_C = YF, YF + FF
se.LINES = LINES                      # se.summarize() builds its Over metrics from this module constant


def _f(v):
    return None if v in ('', 'NULL', None) else float(v)


def load(path, max_year=TEST_YEAR, null_as_zero=False):
    out = []
    with open(path, newline='', encoding='utf-8-sig') as f:
        for r in csv.DictReader(f, delimiter='\t'):
            if int(r['year_start']) > max_year:
                continue                                  # 2026/27 never enters unless --validate
            yc = (_f(r['home_yellow_cards']), _f(r['away_yellow_cards']))
            fl = (_f(r['home_fouls']), _f(r['away_fouls']))
            if null_as_zero and yc == (None, None) and fl[0] is not None and fl[1] is not None:
                yc = (0.0, 0.0)
            out.append({'id': int(r['id']), 'ko': r['kickoff_at'], 'comp': int(r['competition_id']), 'season': int(r['season_id']),
                        'year': int(r['year_start']), 'home': int(r['home_team_id']), 'away': int(r['away_team_id']), 'fl': fl, 'yc': yc})
    return sorted(out, key=lambda m: (m['ko'], m['id']))


def build_dataset(matches, core_ids, years=(TRAIN_YEAR, TEST_YEAR)):
    team, league = defaultdict(list), defaultdict(list)
    for m in matches:
        oky, okf = all(v is not None for v in m['yc']), all(v is not None for v in m['fl'])
        for tid, i in ((m['home'], 0), (m['away'], 1)):
            team[tid].append({'ko': m['ko'], 'yf': m['yc'][i] if oky else None, 'ya': m['yc'][1 - i] if oky else None,
                              'ff': m['fl'][i] if okf else None, 'fa': m['fl'][1 - i] if okf else None})
        if oky:
            league[(m['comp'], m['season'])].append((m['ko'], m['yc'][0], m['yc'][1]))
    kos = {t: [e['ko'] for e in es] for t, es in team.items()}
    lg_ko = {k: [r[0] for r in v] for k, v in league.items()}
    lg_cum = {k: (np.concatenate([[0], np.cumsum([r[1] for r in v])]), np.concatenate([[0], np.cumsum([r[2] for r in v])])) for k, v in league.items()}
    rows, dropped_null = [], 0
    for m in matches:
        if m['comp'] not in core_ids or m['year'] not in years:
            continue
        if any(v is None for v in m['yc']):
            dropped_null += 1
            continue
        f = {}
        for side, tid in (('h', m['home']), ('a', m['away'])):
            for n in WINDOWS:
                f[f'{side}_yf{n}'], f[f'{side}_ya{n}'], f[f'{side}_ny{n}'] = ce.window_stats(team[tid], kos[tid], m['ko'], n, fkey='yf', akey='ya')
                f[f'{side}_ff{n}'], f[f'{side}_fa{n}'], _ = ce.window_stats(team[tid], kos[tid], m['ko'], n, fkey='ff', akey='fa')
        key = (m['comp'], m['season'])
        i = bisect.bisect_left(lg_ko.get(key, []), m['ko'])
        f['lg_n'] = i
        f['lg_home'] = float(lg_cum[key][0][i]) / i if i else None
        f['lg_away'] = float(lg_cum[key][1][i]) / i if i else None
        rows.append({'id': m['id'], 'comp': m['comp'], 'year': m['year'], 'home': m['home'], 'away': m['away'],
                     'x': [np.nan if f[k] is None else float(f[k]) for k in FEATS_C], 'y': {'home': m['yc'][0], 'away': m['yc'][1]}})
    return rows, dropped_null


def fit_poisson(X, y, alpha):
    d = X.shape[1]

    def obj(p):
        eta = np.clip(X @ p[:d] + p[d], -20, 20)
        mu = np.exp(eta)
        return float(np.mean(mu - y * eta + gammaln(y + 1)) + 0.5 * alpha * (p[:d] @ p[:d]))

    def grad(p):
        eta = np.clip(X @ p[:d] + p[d], -20, 20)
        r = np.exp(eta) - y
        return np.concatenate([X.T @ r / len(y) + alpha * p[:d], [r.mean()]])

    p0 = np.concatenate([np.zeros(d), [math.log(max(y.mean(), 1e-6))]])
    res = minimize(obj, p0, jac=grad, method='L-BFGS-B')
    return res.x[:d], res.x[d]


def pois_nll(y, mu):
    return float(-poisson.logpmf(y, mu).mean())


def pois_pmf(mu, kmax=Y_MAX):
    return poisson.pmf(np.arange(kmax + 1)[None, :], np.asarray(mu)[:, None])


def dispersion(y, mu):
    r2 = (y - mu) ** 2 / mu
    return {'pearson_mean': float(np.mean(r2)), 'pearson_se': float(r2.std() / math.sqrt(len(r2))), 'var_to_mean_observed': float(y.var() / y.mean()),
            'pred_var_to_mean': 1.0}                                       # Poisson: variance = mean


def run(rows, comp_names, train_years=(TRAIN_YEAR,), test_years=(TEST_YEAR,), fixed_alpha=None, exclude_ids=frozenset()):
    year = np.array([r['year'] for r in rows])
    tr = np.isin(year, train_years)
    te = np.isin(year, test_years) & ~np.array([r['id'] in exclude_ids for r in rows])
    comp = np.array([r['comp'] for r in rows])
    X = np.array([r['x'] for r in rows])
    cols = {'B': [FEATS_C.index(k) for k in FEATS_B], 'C': list(range(len(FEATS_C)))}
    Z = {}
    for k, ix in cols.items():
        Xk = X[:, ix]
        med = np.nanmedian(Xk[tr], axis=0)
        Xi = np.where(np.isnan(Xk), med, Xk)
        mean, sd = Xi[tr].mean(axis=0), Xi[tr].std(axis=0)
        sd[sd == 0] = 1.0
        Z[k] = (Xi - mean) / sd
    idx = np.arange(len(rows))
    cut = idx[tr][int(tr.sum() * 0.7)]
    inner_fit, inner_val = tr & (idx < cut), tr & (idx >= cut)
    out = {'n_train': int(tr.sum()), 'n_test': int(te.sum()), 'features_B': FEATS_B, 'features_C': FEATS_C, 'alpha_grid': list(ALPHAS),
           'test_missing_share': {k: float(np.isnan(X[te][:, i]).mean()) for i, k in enumerate(FEATS_C) if np.isnan(X[te][:, i]).any()},
           'test_share_window10_incomplete_yellows': {s: float((X[te][:, FEATS_C.index(f'{s}_ny10')] < 10).mean()) for s in ('h', 'a')},
           'zero_both_rows': int(sum(1 for r in rows if r['y']['home'] == 0 and r['y']['away'] == 0)), 'sides': {}}
    for side in ('home', 'away'):
        y = np.array([r['y'][side] for r in rows], float)
        base = np.zeros(len(rows))
        for c in np.unique(comp):
            sel = comp == c
            base[sel] = y[tr & sel].mean() if (tr & sel).any() else y[tr].mean()
        sc = {}
        if fixed_alpha is not None:
            alpha = fixed_alpha
        else:
            for a in ALPHAS:
                tot = 0.0
                for k in ('B', 'C'):
                    w, b = fit_poisson(Z[k][inner_fit], y[inner_fit], a)
                    tot += pois_nll(y[inner_val], np.exp(Z[k][inner_val] @ w + b))
                sc[a] = tot
            alpha = min(sc, key=sc.get)
        mu = {'A': base}
        coefs = {}
        for k in ('B', 'C'):
            w, b = fit_poisson(Z[k][tr], y[tr], alpha)
            mu[k] = np.exp(Z[k] @ w + b)
            coefs[k] = {n: float(v) for n, v in zip(FEATS_B if k == 'B' else FEATS_C, w)}
        yt = y[te]
        res = {k: se.summarize(pois_pmf(mu[k][te]), yt) for k in mu}
        side_out = {'alpha': alpha, 'inner_scores': sc, 'coef_standardised': coefs}
        for k in mu:
            within = {comp_names[int(c)]: ce.corr(res[k]['mu'][comp[te] == c], yt[comp[te] == c]) for c in np.unique(comp[te])}
            side_out[k] = {**se.strip(res[k]), 'dispersion_test': dispersion(yt, mu[k][te]), 'dispersion_train': dispersion(y[tr], mu[k][tr]),
                           'corr_within_competition': within, 'mean_corr_within_competition': float(np.nanmean(list(within.values())))}
        for a_, b_ in (('B', 'A'), ('C', 'A'), ('C', 'B')):
            d = res[a_]['logloss_each'] - res[b_]['logloss_each']
            side_out[f'delta_logloss_{a_}_minus_{b_}'] = {'mean': float(d.mean()), 'ci95': cj.paired_ci(d), 'first_better_share': float((d < 0).mean())}
            side_out[f'delta_mae_{a_}_minus_{b_}'] = float(res[a_]['mae'] - res[b_]['mae'])
            side_out[f'delta_over_{a_}_minus_{b_}'] = {}
            for t in LINES:
                yo = (yt > t).astype(float)
                ll = lambda p: -(yo * np.log(p) + (1 - yo) * np.log(1 - p))
                pa_, pb_ = res[a_]['over_p'][str(t)], res[b_]['over_p'][str(t)]
                dl, db = ll(pa_) - ll(pb_), (pa_ - yo) ** 2 - (pb_ - yo) ** 2
                side_out[f'delta_over_{a_}_minus_{b_}'][str(t)] = {'logloss': {'mean': float(dl.mean()), 'ci95': cj.paired_ci(dl)},
                                                                     'brier': {'mean': float(db.mean()), 'ci95': cj.paired_ci(db)}}
        # incremental contribution of the fouls: does C order matches differently from B in a way that matches the outcome?
        side_out['C_vs_B'] = {'corr_y_minus_B__C_minus_B': ce.corr(yt - mu['B'][te], mu['C'][te] - mu['B'][te]),
                              'corr_mu_B_mu_C': ce.corr(mu['B'][te], mu['C'][te])}
        side_out['by_competition'] = {}
        for c in np.unique(comp[te]):
            s = comp[te] == c
            dcb = res['C']['logloss_each'][s] - res['B']['logloss_each'][s]
            dba = res['B']['logloss_each'][s] - res['A']['logloss_each'][s]
            side_out['by_competition'][comp_names[int(c)]] = {
                'n': int(s.sum()), 'obs_mean': float(yt[s].mean()), 'obs_var': float(yt[s].var()),
                **{f'logloss_{k}': float(res[k]['logloss_each'][s].mean()) for k in mu}, **{f'pred_mean_{k}': float(res[k]['mu'][s].mean()) for k in mu},
                'delta_B_minus_A': float(dba.mean()), 'delta_B_minus_A_ci95': cj.paired_ci(dba),
                'delta_C_minus_B': float(dcb.mean()), 'delta_C_minus_B_ci95': cj.paired_ci(dcb)}
        out['sides'][side] = side_out
    return out


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--matches-tsv', required=True)
    ap.add_argument('--competitions-tsv', required=True)
    ap.add_argument('--out', required=True)
    ap.add_argument('--validate', action='store_true')
    a = ap.parse_args()
    t0 = time.perf_counter()
    with open(a.competitions_tsv, newline='', encoding='utf-8-sig') as f:
        comps = {int(r['id']): r['slug'] for r in csv.DictReader(f, delimiter='\t')}
    core_ids = {i for i, s in comps.items() if s in ce.CORE_SLUGS}
    if a.validate:
        res = {}
        for name, naz, excl in (('as_recorded', False, False), ('excl_suspect_0', False, True), ('null_as_zero', True, False)):
            matches = load(a.matches_tsv, max_year=2026, null_as_zero=naz)
            rows, dropped = build_dataset(matches, core_ids, years=(2024, 2025, 2026))
            suspect = {r['id'] for r in rows if r['year'] == 2026 and r['y']['home'] == 0 and r['y']['away'] == 0} if excl else frozenset()
            res[name] = run(rows, comps, (2024, 2025), (2026,), 1.0, suspect)
            res[name]['target_rows_dropped_null_yellows'] = dropped
            res[name]['excluded_suspect_ids'] = sorted(suspect)
            res[name]['zero_both_rows_2026'] = int(sum(1 for r in rows if r['year'] == 2026 and r['y']['home'] == 0 and r['y']['away'] == 0))
        res['seconds'] = round(time.perf_counter() - t0, 1)
        with open(a.out, 'w', encoding='utf-8') as f:
            json.dump(res, f, indent=1)
        print(json.dumps({k: (v['n_train'], v['n_test']) for k, v in res.items() if k != 'seconds'} | {'seconds': res['seconds']}))
        return
    rows, dropped = build_dataset(load(a.matches_tsv), core_ids)
    res = run(rows, comps)
    res['target_rows_dropped_null_yellows'] = dropped
    res['seconds'] = round(time.perf_counter() - t0, 1)
    with open(a.out, 'w', encoding='utf-8') as f:
        json.dump(res, f, indent=1)
    print(json.dumps({'n_train': res['n_train'], 'n_test': res['n_test'], 'dropped_null': dropped, 'seconds': res['seconds']}))


if __name__ == '__main__':
    main()
