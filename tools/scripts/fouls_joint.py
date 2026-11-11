"""
Step 110 — distribution of TOTAL fouls of a match: independent NB convolution vs NB + discrete Gaussian copula (offline only).

Same design as sot_joint.py (Step 99): the individual NB2 models are the frozen Step 107-109 ones (15 features, alpha 0.1 home / 1.0 away,
no tuning) and corner_joint.py provides the copula, joint pmf, Over probabilities and paired CI.

  A  independent : rho = 0 (same code path / truncation as B, i.e. the sum of two independent NB)
  B  copula      : rho = ML on OUT-OF-SAMPLE marginals of the training period (NB fitted on the earlier part of the training years, scored on
                   the later part). No test match is used.

  dev   : NB fitted on 2024/25; rho from the last 30% of 2024/25 scored with an NB fitted on the first 70%  -> test 2025/26
  final : NB fitted on 2024/25+2025/26; rho from 2025/26 scored with the NB fitted on 2024/25              -> test 2026/27 (diagnostic only)

The residual dependence (Pearson residuals of the OOS marginals) is reported next to the raw home/away correlation.

Usage: py -3 tools/scripts/fouls_joint.py --matches-tsv M.tsv --competitions-tsv C.tsv --out R.json
"""
import argparse
import csv
import json
import time

import numpy as np

import corner_experiment as ce
import corner_joint as cj
import fouls_experiment as fe

ALPHA = {'home': 0.1, 'away': 1.0}
LINES = (18.5, 20.5, 22.5, 24.5, 26.5, 28.5)
K = 45                       # fouls per side kept in the joint table (NB mean ~12, truncated mass is checked)


def standardise(X, train_mask):
    med = np.nanmedian(X[train_mask], axis=0)
    Xi = np.where(np.isnan(X), med, X)
    mean, sd = Xi[train_mask].mean(axis=0), Xi[train_mask].std(axis=0)
    sd[sd == 0] = 1.0
    return (Xi - mean) / sd


def marginals(Z, Y, fit_mask):
    out = {}
    for side in ('home', 'away'):
        w, b, phi = ce.fit_nb(Z[fit_mask], Y[side][fit_mask], ALPHA[side])
        out[side] = (np.exp(Z @ w + b), phi)
    return out


def oos_rho(X, Y, fit_mask, val_mask):
    m = marginals(standardise(X, fit_mask), Y, fit_mask)
    rho = cj.fit_rho(Y['home'][val_mask], Y['away'][val_mask], m['home'][0][val_mask], m['home'][1], m['away'][0][val_mask], m['away'][1])
    res = {s: (Y[s][val_mask] - m[s][0][val_mask]) / np.sqrt(m[s][0][val_mask] + m[s][1] * m[s][0][val_mask] ** 2) for s in ('home', 'away')}
    return rho, {'n': int(val_mask.sum()), 'raw_corr_home_away': ce.corr(Y['home'][val_mask], Y['away'][val_mask]),
                 'residual_pearson_corr': ce.corr(res['home'], res['away'])}


def evaluate(X, Y, train_mask, test_mask, rho):
    m = marginals(standardise(X, train_mask), Y, train_mask)
    idx = np.where(test_mask)[0]
    yt = Y['home'][idx] + Y['away'][idx]
    out, store = {}, {}
    for name, r in (('A_independent', 0.0), ('B_copula', rho)):
        tot_ll, mean_t, var_t = np.zeros(len(idx)), np.zeros(len(idx)), np.zeros(len(idx))
        over = np.zeros((len(idx), len(LINES)))
        mass_lost, hm, am, corr_i = [], np.zeros(len(idx)), np.zeros(len(idx)), []
        for n, i in enumerate(idx):
            P, mass = cj.joint_pmf(m['home'][0][i], m['home'][1], m['away'][0][i], m['away'][1], r, k=K)
            tp = cj.total_pmf(P)
            tot_ll[n] = -np.log(max(tp[int(yt[n])], 1e-300)) if yt[n] < len(tp) else 700.0
            mean_t[n], var_t[n] = cj.moments(tp)
            over[n] = cj.over_probs(tp, LINES)
            mass_lost.append(1.0 - mass)
            g = np.arange(P.shape[0])
            ph_, pa_ = P.sum(1), P.sum(0)
            hm[n], am[n] = (ph_ * g).sum(), (pa_ * g).sum()
            vh, va = (ph_ * (g - hm[n]) ** 2).sum(), (pa_ * (g - am[n]) ** 2).sum()
            corr_i.append(((np.outer(g - hm[n], g - am[n]) * P).sum()) / np.sqrt(vh * va))
        store[name] = {'ll': tot_ll, 'over': over}
        out[name] = {'total_logloss': float(tot_ll.mean()), 'mae_total': float(np.abs(yt - mean_t).mean()),
                     'pred_total_mean': float(mean_t.mean()), 'obs_total_mean': float(yt.mean()),
                     'pred_total_var': float(var_t.mean() + mean_t.var()), 'obs_total_var': float(yt.var()),
                     'pred_cond_var_mean': float(var_t.mean()), 'mean_sq_resid': float(((yt - mean_t) ** 2).mean()),
                     'corr_pred_obs': ce.corr(mean_t, yt), 'max_truncated_mass': float(np.max(mass_lost)),
                     'implied_pearson_corr': float(np.mean(corr_i)),
                     'marginal_mean_gap_home': float(np.abs(hm - m['home'][0][idx]).max()),
                     'marginal_mean_gap_away': float(np.abs(am - m['away'][0][idx]).max()), 'over': {}}
        for k, t in enumerate(LINES):
            out[name]['over'][str(t)] = cj.binary_metrics(np.clip(over[:, k], 1e-12, 1 - 1e-12), (yt > t).astype(float))
    d = store['B_copula']['ll'] - store['A_independent']['ll']
    out['delta_total_logloss_B_minus_A'] = {'mean': float(d.mean()), 'ci95': cj.paired_ci(d), 'B_better_share': float((d < 0).mean())}
    out['delta_over'] = {}
    for k, t in enumerate(LINES):
        yo = (yt > t).astype(float)
        pa_, pb_ = (np.clip(store[n]['over'][:, k], 1e-12, 1 - 1e-12) for n in ('A_independent', 'B_copula'))
        ll = lambda p: -(yo * np.log(p) + (1 - yo) * np.log(1 - p))
        dl, db = ll(pb_) - ll(pa_), (pb_ - yo) ** 2 - (pa_ - yo) ** 2
        out['delta_over'][str(t)] = {'logloss': {'mean': float(dl.mean()), 'ci95': cj.paired_ci(dl)}, 'brier': {'mean': float(db.mean()), 'ci95': cj.paired_ci(db)}}
    out['raw_corr_home_away_test'] = ce.corr(Y['home'][test_mask], Y['away'][test_mask])
    out['rho'], out['n_train'], out['n_test'] = rho, int(train_mask.sum()), int(test_mask.sum())
    return out


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--matches-tsv', required=True)
    ap.add_argument('--competitions-tsv', required=True)
    ap.add_argument('--out', required=True)
    a = ap.parse_args()
    t0 = time.perf_counter()
    with open(a.competitions_tsv, newline='', encoding='utf-8-sig') as f:
        core_ids = {int(r['id']) for r in csv.DictReader(f, delimiter='\t') if r['slug'] in ce.CORE_SLUGS}
    rows = fe.build_dataset(fe.load(a.matches_tsv), core_ids, years=(2024, 2025, 2026))
    year = np.array([r['year'] for r in rows])
    X = np.array([r['x'] for r in rows])
    Y = {s: np.array([r['y'][s] for r in rows], float) for s in ('home', 'away')}
    idx = np.arange(len(rows))
    y24 = np.where(year == 2024)[0]
    cut = y24[int(len(y24) * 0.7)]
    rho_dev, dep_dev = oos_rho(X, Y, (year == 2024) & (idx < cut), (year == 2024) & (idx >= cut))
    rho_fin, dep_fin = oos_rho(X, Y, year == 2024, year == 2025)
    res = {'dependence': {'dev': dep_dev, 'final': dep_fin}}
    res['dev_2025_26'] = evaluate(X, Y, year == 2024, year == 2025, rho_dev)
    res['final_2026_27_diagnostic'] = evaluate(X, Y, np.isin(year, (2024, 2025)), year == 2026, rho_fin)
    res['seconds'] = round(time.perf_counter() - t0, 1)
    with open(a.out, 'w', encoding='utf-8') as f:
        json.dump(res, f, indent=1)
    print(json.dumps({'rho_dev': rho_dev, 'rho_final': rho_fin, 'dep': res['dependence'], 'seconds': res['seconds']}))


if __name__ == '__main__':
    main()
