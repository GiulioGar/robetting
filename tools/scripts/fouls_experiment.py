"""
Step 107 — first predictive experiment for FOULS COMMITTED by home / away, offline only.

Reuses the CORNER/SoT machinery (corner_experiment.window_stats / fit_nb / nb_logpmf / fit_nb_dispersion, corner_joint.paired_ci,
sot_experiment.nb_pmf_matrix / summarize / strip); nothing in Laravel, the DB or the other models is touched.
Input: a read-only matches TSV (same columns as the corner export with home_fouls, away_fouls instead of corners) + the competitions TSV.

Point-in-time features per team (last 5 / 10 finished matches in ANY competition strictly before kickoff, averaged over the matches WITH fouls
data, NaN when none, explicit counts of matches with data):
  fouls committed (for) / fouls suffered (= committed by the opponents, against), windows 5 and 10, + competition-season mean of home / away
  fouls before the kickoff and its count. Home/away context: home and away sides are fitted by separate models (side-specific intercept and
  coefficients) and the competition mean is split by side.
Missing averages are imputed with the TRAIN median only; matches without fouls statistics are missing, never 0 (zero-foul rows are counted and reported).

Models (home and away fitted separately; train = 2024/25 ONLY, test = 2025/26, 2026/27 never loaded):
  A baseline : per competition and side mean of the train fouls, NB with a train dispersion.
  B NB2      : log link, L2 penalty `alpha` on STANDARDISED features (0.5*alpha*||w||^2 added to the MEAN NLL), same as the SoT step.
alpha is chosen ONCE per side from {0.01, 0.1, 1.0} on a chronological split INSIDE the train set (first 70% fit, last 30% score), then B is
refitted on the whole train set. The test set selects nothing.

Step 108 (--validate): final check, NO new parameters. Train = 2024/25 + 2025/26, test = 2026/27 evaluated once, alpha FIXED to the Step 107
choice (home 0.1, away 1.0), same 15 features, same median/standardisation estimated on train. 2026/27 selects/corrects nothing.

Usage: py -3 tools/scripts/fouls_experiment.py --matches-tsv M.tsv --competitions-tsv C.tsv --out R.json [--validate]
"""
import argparse
import bisect
import csv
import json
import time
from collections import defaultdict

import numpy as np
from scipy.stats import rankdata

import corner_experiment as ce
import corner_joint as cj
import sot_experiment as se

TRAIN_YEAR, TEST_YEAR = 2024, 2025
ALPHAS = (0.01, 0.1, 1.0)
Y_MAX = 60
WINDOWS = (5, 10)
FEATS = [f'{s}_{k}' for s in ('h', 'a') for k in ('ff5', 'fa5', 'n5', 'ff10', 'fa10', 'n10')] + ['lg_home', 'lg_away', 'lg_n']


def _f(v):
    return None if v in ('', 'NULL', None) else float(v)


def load(path):
    out = []
    with open(path, newline='', encoding='utf-8-sig') as f:
        for r in csv.DictReader(f, delimiter='\t'):
            out.append({'id': int(r['id']), 'ko': r['kickoff_at'], 'comp': int(r['competition_id']), 'season': int(r['season_id']),
                        'year': int(r['year_start']), 'home': int(r['home_team_id']), 'away': int(r['away_team_id']),
                        'fl': (_f(r['home_fouls']), _f(r['away_fouls']))})
    return sorted(out, key=lambda m: (m['ko'], m['id']))


def build_dataset(matches, core_ids, years):
    """Entries use the keys of corner_experiment.window_stats: ff = fouls committed by the team, fa = committed by the opponent."""
    team, league = defaultdict(list), defaultdict(list)
    for m in matches:
        ok = all(v is not None for v in m['fl'])
        for tid, venue, i in ((m['home'], 'H', 0), (m['away'], 'A', 1)):
            team[tid].append({'ko': m['ko'], 'venue': venue, 'ff': m['fl'][i] if ok else None, 'fa': m['fl'][1 - i] if ok else None})
        if ok:
            league[(m['comp'], m['season'])].append((m['ko'], m['fl'][0], m['fl'][1]))
    kos = {t: [e['ko'] for e in es] for t, es in team.items()}
    lg_ko = {k: [r[0] for r in v] for k, v in league.items()}
    lg_cum = {k: (np.concatenate([[0], np.cumsum([r[1] for r in v])]), np.concatenate([[0], np.cumsum([r[2] for r in v])])) for k, v in league.items()}
    rows = []
    for m in matches:
        if m['comp'] not in core_ids or m['year'] not in years or any(v is None for v in m['fl']):
            continue
        f = {}
        for side, tid in (('h', m['home']), ('a', m['away'])):
            for n in WINDOWS:
                f[f'{side}_ff{n}'], f[f'{side}_fa{n}'], f[f'{side}_n{n}'] = ce.window_stats(team[tid], kos[tid], m['ko'], n, fkey='ff', akey='fa')
        key = (m['comp'], m['season'])
        i = bisect.bisect_left(lg_ko.get(key, []), m['ko'])
        f['lg_n'] = i
        f['lg_home'] = float(lg_cum[key][0][i]) / i if i else None
        f['lg_away'] = float(lg_cum[key][1][i]) / i if i else None
        rows.append({'id': m['id'], 'comp': m['comp'], 'year': m['year'], 'home': m['home'], 'away': m['away'],
                     'x': [np.nan if f[k] is None else float(f[k]) for k in FEATS], 'y': {'home': m['fl'][0], 'away': m['fl'][1]}})
    return rows


def team_level(rows_idx, tid, mu_a, mu_b, y):
    """Per-team mean predicted/observed (team >= 10 test matches on that side): does B rank teams, and does A (comp mean only) not?"""
    d = defaultdict(list)
    for j, t in zip(range(len(y)), tid):
        d[t].append(j)
    ks = [k for k, v in d.items() if len(v) >= 10]
    ob = np.array([y[d[k]].mean() for k in ks])
    pb = np.array([mu_b[d[k]].mean() for k in ks])
    pa = np.array([mu_a[d[k]].mean() for k in ks])
    top = np.argsort(pb)
    t3 = len(ks) // 3
    return {'n_teams': len(ks), 'corr_B_vs_observed': ce.corr(pb, ob), 'corr_A_vs_observed': ce.corr(pa, ob),
            'obs_mean_lowest_third_by_B': float(ob[top[:t3]].mean()), 'obs_mean_highest_third_by_B': float(ob[top[-t3:]].mean())}


def run(rows, comp_names, train_years=(TRAIN_YEAR,), test_years=(TEST_YEAR,), fixed_alpha=None):
    year = np.array([r['year'] for r in rows])
    tr, te = np.isin(year, train_years), np.isin(year, test_years)
    comp = np.array([r['comp'] for r in rows])
    X = np.array([r['x'] for r in rows])
    nan_share = {k: float(np.isnan(X[te][:, i]).mean()) for i, k in enumerate(FEATS) if np.isnan(X[te][:, i]).any()}
    med = np.nanmedian(X[tr], axis=0)
    Xi = np.where(np.isnan(X), med, X)
    mean, sd = Xi[tr].mean(axis=0), Xi[tr].std(axis=0)
    sd[sd == 0] = 1.0
    Z = (Xi - mean) / sd
    idx = np.arange(len(rows))
    cut = idx[tr][int(tr.sum() * 0.7)]
    inner_fit, inner_val = tr & (idx < cut), tr & (idx >= cut)
    n10 = {s: X[te][:, FEATS.index(f'{s}_n10')] for s in ('h', 'a')}
    out = {'n_train': int(tr.sum()), 'n_test': int(te.sum()), 'features': FEATS, 'alpha_grid': list(ALPHAS),
           'test_features_missing_share': nan_share,
           'test_share_team_window10_incomplete': {s: float((n10[s] < 10).mean()) for s in n10},
           'zero_foul_rows': {s: int(sum(1 for r, t in zip(rows, tr | te) if t and r['y'][s] == 0)) for s in ('home', 'away')},
           'sides': {}}
    for side in ('home', 'away'):
        y = np.array([r['y'][side] for r in rows], float)
        base = np.zeros(len(rows))
        for c in np.unique(comp):
            sel = comp == c
            base[sel] = y[tr & sel].mean() if (tr & sel).any() else y[tr].mean()
        phi_a = ce.fit_nb_dispersion(y[tr], base[tr])
        sc = {}
        if fixed_alpha:
            aB = fixed_alpha[side]
        else:
            for a in ALPHAS:
                w, b, phi = ce.fit_nb(Z[inner_fit], y[inner_fit], a)
                sc[a] = float(-ce.nb_logpmf(y[inner_val], np.exp(Z[inner_val] @ w + b), phi).mean())
            aB = min(sc, key=sc.get)
        w, b, phi_b = ce.fit_nb(Z[tr], y[tr], aB)
        mu_b = np.exp(Z @ w + b)
        yt = y[te]
        rA = se.summarize(se.nb_pmf_matrix(base[te], phi_a, Y_MAX), yt)
        rB = se.summarize(se.nb_pmf_matrix(mu_b[te], phi_b, Y_MAX), yt)
        d = rB['logloss_each'] - rA['logloss_each']
        tid = [r[side] for r, t in zip(rows, te) if t]
        res = {'A': {**se.strip(rA), 'dispersion': phi_a}, 'B': {**se.strip(rB), 'alpha': aB, 'inner_scores': sc, 'dispersion': phi_b},
               'delta_logloss_B_minus_A': {'mean': float(d.mean()), 'ci95': cj.paired_ci(d), 'B_better_share': float((d < 0).mean())},
               'coef_standardised': {k: float(v) for k, v in zip(FEATS, w)}}
        res['B']['obs_var_to_mean'] = float(yt.var() / yt.mean())
        # discrimination beyond the competition mean: residual of y over A explained by B's departure from A
        res['B']['corr_y_minus_A__B_minus_A'] = ce.corr(mu_b[te] - base[te], yt - base[te])
        res['B']['spearman_within_competition_mean'] = float(np.mean([
            np.corrcoef(rankdata(rB['mu'][comp[te] == c]), rankdata(yt[comp[te] == c]))[0, 1] for c in np.unique(comp[te])]))
        res['team_level'] = team_level(None, tid, base[te], mu_b[te], yt)
        res['by_competition'] = {}
        for c in np.unique(comp[te]):
            s = comp[te] == c
            res['by_competition'][comp_names.get(int(c), str(c))] = {
                'n': int(s.sum()), 'obs_mean': float(yt[s].mean()), 'obs_var': float(yt[s].var()), 'logloss_A': float(rA['logloss_each'][s].mean()),
                'logloss_B': float(rB['logloss_each'][s].mean()), 'delta': float(d[s].mean()), 'delta_ci95': cj.paired_ci(d[s]),
                'corr_B': ce.corr(rB['mu'][s], yt[s]), 'corr_A': ce.corr(rA['mu'][s], yt[s]), 'pred_mean_A': float(rA['mu'][s].mean()),
                'pred_mean_B': float(rB['mu'][s].mean()), 'pred_mean_sd_B': float(rB['mu'][s].std()),
                'share_n10_incomplete': float((np.minimum(n10['h'], n10['a'])[s] < 10).mean())}
        out['sides'][side] = res
    return out


SHRINK_K = 30            # Step 109: prior weight (matches) of the historical competition-side mean, fixed a priori, never tuned
THRESHOLDS = (8.5, 10.5, 12.5, 14.5)


def _over_stats(p, o):
    p = np.clip(p, 1e-12, 1 - 1e-12)
    return {'pred_mean': float(p.mean()), 'obs_freq': float(o.mean()), 'brier': float(((p - o) ** 2).mean()),
            'logloss': float(-(o * np.log(p) + (1 - o) * np.log(1 - p)).mean())}


def diagnose(rows, comp_names, train_years, test_years, fixed_alpha):
    """Step 109: A original baseline, B point-in-time league-season mean shrunk to the train competition-side mean with weight SHRINK_K,
    C the frozen NB2 (same fit as run(), fixed alpha). Everything estimated on train only; dispersions of A/B on train."""
    year = np.array([r['year'] for r in rows])
    tr, te = np.isin(year, train_years), np.isin(year, test_years)
    comp = np.array([r['comp'] for r in rows])
    X = np.array([r['x'] for r in rows])
    med = np.nanmedian(X[tr], axis=0)
    Xi = np.where(np.isnan(X), med, X)
    mean, sd = Xi[tr].mean(axis=0), Xi[tr].std(axis=0)
    sd[sd == 0] = 1.0
    Z = (Xi - mean) / sd
    lg_n = np.nan_to_num(X[:, FEATS.index('lg_n')])
    out = {'train_years': list(train_years), 'test_years': list(test_years), 'n_train': int(tr.sum()), 'n_test': int(te.sum()), 'shrink_k': SHRINK_K,
           'sides': {}}
    for side in ('home', 'away'):
        y = np.array([r['y'][side] for r in rows], float)
        lg = X[:, FEATS.index('lg_home' if side == 'home' else 'lg_away')]
        prior = np.zeros(len(rows))
        for c in np.unique(comp):
            sel = comp == c
            prior[sel] = y[tr & sel].mean() if (tr & sel).any() else y[tr].mean()
        mu_a = prior
        mu_b = (lg_n * np.nan_to_num(lg) + SHRINK_K * prior) / (lg_n + SHRINK_K)
        phi_a = ce.fit_nb_dispersion(y[tr], mu_a[tr])
        phi_b = ce.fit_nb_dispersion(y[tr], mu_b[tr])
        w, b, phi_c = ce.fit_nb(Z[tr], y[tr], fixed_alpha[side])
        mu_c = np.exp(Z @ w + b)
        yt = y[te]
        models = {'A': (mu_a, phi_a), 'B': (mu_b, phi_b), 'C': (mu_c, phi_c)}
        pm = {k: se.nb_pmf_matrix(m[te], ph, Y_MAX) for k, (m, ph) in models.items()}
        res = {k: se.summarize(pm[k], yt) for k in models}
        side_out = {'dispersion': {k: models[k][1] for k in models}}
        for k in models:
            comps_te = comp[te]
            within = {comp_names[int(c)]: ce.corr(res[k]['mu'][comps_te == c], yt[comps_te == c]) for c in np.unique(comps_te)}
            side_out[k] = {**se.strip(res[k]), 'corr_within_competition': within,
                           'mean_corr_within_competition': float(np.nanmean(list(within.values())))}
        for a_, b_ in (('C', 'A'), ('C', 'B'), ('B', 'A')):
            d = res[a_]['logloss_each'] - res[b_]['logloss_each']
            side_out[f'delta_logloss_{a_}_minus_{b_}'] = {'mean': float(d.mean()), 'ci95': cj.paired_ci(d), 'first_better_share': float((d < 0).mean())}
            side_out[f'delta_mae_{a_}_minus_{b_}'] = float(res[a_]['mae'] - res[b_]['mae'])
        # distribution calibration on the individual thresholds
        side_out['thresholds'] = {}
        for k in models:
            cdf = np.cumsum(pm[k], axis=1)
            tv = {}
            for t in THRESHOLDS:
                po = 1.0 - cdf[:, int(np.floor(t))]
                o = (yt > t).astype(float)
                row = _over_stats(po, o)
                row['by_competition'] = {comp_names[int(c)]: {'pred': float(np.clip(po[comp[te] == c], 0, 1).mean()), 'obs': float(o[comp[te] == c].mean()),
                                                              'n': int((comp[te] == c).sum())} for c in np.unique(comp[te])}
                tv[str(t)] = row
            side_out['thresholds'][k] = tv
        # variance diagnostic: predicted conditional variance vs squared residual, overall and by tertile of mu (C)
        mu_t, ph = mu_c[te], phi_c
        var_t = mu_t + ph * mu_t ** 2
        order = np.argsort(mu_t)
        side_out['variance_C'] = {'pred_cond_var_mean': float(var_t.mean()), 'mean_sq_resid': float(((yt - mu_t) ** 2).mean()),
                                  'ratio_resid_over_pred': float(((yt - mu_t) ** 2).mean() / var_t.mean()),
                                  'by_mu_tertile': [{'pred_var': float(var_t[g].mean()), 'sq_resid': float(((yt[g] - mu_t[g]) ** 2).mean())}
                                                    for g in np.array_split(order, 3)]}
        out["sides"][side] = side_out
    return out


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--matches-tsv', required=True)
    ap.add_argument('--competitions-tsv', required=True)
    ap.add_argument('--out', required=True)
    ap.add_argument('--validate', action='store_true')
    ap.add_argument('--diagnose', action='store_true')
    a = ap.parse_args()
    t0 = time.perf_counter()
    with open(a.competitions_tsv, newline='', encoding='utf-8-sig') as f:
        comps = {int(r['id']): r['slug'] for r in csv.DictReader(f, delimiter='\t')}
    core_ids = {i for i, s in comps.items() if s in ce.CORE_SLUGS}
    if a.diagnose:
        rows = build_dataset(load(a.matches_tsv), core_ids, years=(2024, 2025, 2026))
        fa = {'home': 0.1, 'away': 1.0}
        res = {'eval_2025_26': diagnose(rows, comps, (2024,), (2025,), fa),
               'diagnostic_2026_27_already_examined': diagnose(rows, comps, (2024, 2025), (2026,), fa)}
        with open(a.out, 'w', encoding='utf-8') as f:
            json.dump(res, f, indent=1)
        print(json.dumps({'seconds': round(time.perf_counter() - t0, 1)}))
        return
    if a.validate:
        matches = load(a.matches_tsv)
        rows = build_dataset(matches, core_ids, years=(2024, 2025, 2026))
        res = run(rows, comps, (2024, 2025), (2026,), {'home': 0.1, 'away': 1.0})
        cov = defaultdict(lambda: [0, 0])
        for m in matches:
            if m['year'] == 2026 and comps[m['comp']] in ce.CORE_SLUGS:
                cov[comps[m['comp']]][0] += 1
                cov[comps[m['comp']]][1] += all(v is not None for v in m['fl'])
        res['coverage_2026_core'] = {k: {'finished': v[0], 'valid_fouls': v[1], 'pct': round(100 * v[1] / v[0], 1)} for k, v in cov.items()}
    else:
        matches = [m for m in load(a.matches_tsv) if m['year'] <= TEST_YEAR]   # 2026/27 is never used
        rows = build_dataset(matches, core_ids, years=(TRAIN_YEAR, TEST_YEAR))
        res = run(rows, comps)
    res['seconds'] = round(time.perf_counter() - t0, 1)
    with open(a.out, 'w', encoding='utf-8') as f:
        json.dump(res, f, indent=1)
    print(json.dumps({'n_train': res['n_train'], 'n_test': res['n_test'], 'seconds': res['seconds']}))


if __name__ == '__main__':
    main()
