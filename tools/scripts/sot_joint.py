"""
Step 99 — joint distribution of home / away SHOTS ON TARGET: independent NB vs NB + Gaussian copula (offline only).

Reuses sot_experiment.py (dataset, features, NB marginals via corner_experiment.fit_nb) and corner_joint.py (discrete Gaussian copula,
joint pmf, Over probabilities, paired CI). The individual NB model is unchanged: alpha = 1.0 as frozen in Step 98.

  A  independent : rho = 0 (same code path / truncation as B, i.e. the sum of two independent NB)
  B  copula      : rho estimated for SoT ONLY, by maximum likelihood on OUT-OF-SAMPLE marginals of the training period:
                   the NB is fitted on the first 70% (Step 97 test) / on 2024/25 (Step 99 final) and predicts the later training matches;
                   rho maximises the likelihood of those later (home, away) pairs. No test match and no CORNER value is used.

Two evaluations, same method, parameters frozen before each test is scored:
  dev   : train 2024/25 (rho from its last 30% scored out-of-sample)            -> test 2025/26 (1755 matches)
  final : train 2024/25 + 2025/26 (rho from 2025/26 scored with a 2024/25 NB)   -> test 2026/27 (500 matches), no further correction

Usage: py -3 tools/scripts/sot_joint.py --matches-tsv M.tsv --competitions-tsv C.tsv --out R.json
"""
import argparse
import csv
import json
import time

import numpy as np

import corner_experiment as ce
import corner_joint as cj
import sot_experiment as se

ALPHA = 1.0
LINES = (6.5, 7.5, 8.5, 9.5, 10.5, 11.5)


def marginals(Z, Y, fit_mask, alpha=ALPHA):
    """NB2 marginals fitted on fit_mask only; returns {side: (mu for every row, dispersion)}."""
    out = {}
    for side in ('home', 'away'):
        w, b, phi = ce.fit_nb(Z[fit_mask], Y[side][fit_mask], alpha)
        out[side] = (np.exp(Z @ w + b), phi)
    return out


def standardise(X, train_mask):
    med = np.nanmedian(X[train_mask], axis=0)
    Xi = np.where(np.isnan(X), med, X)
    mean, sd = Xi[train_mask].mean(axis=0), Xi[train_mask].std(axis=0)
    sd[sd == 0] = 1.0
    return (Xi - mean) / sd


def oos_rho(X, Y, fit_mask, val_mask):
    """Copula parameter from validation pairs scored with marginals fitted on fit_mask only (preprocessing from fit_mask too)."""
    m = marginals(standardise(X, fit_mask), Y, fit_mask)
    return cj.fit_rho(Y['home'][val_mask], Y['away'][val_mask], m['home'][0][val_mask], m['home'][1], m['away'][0][val_mask], m['away'][1])


def evaluate(X, Y, train_mask, test_mask, rho):
    m = marginals(standardise(X, train_mask), Y, train_mask)
    idx = np.where(test_mask)[0]
    yt = Y['home'][idx] + Y['away'][idx]
    out, store = {}, {}
    for name, r in (('A_independent', 0.0), ('B_copula', rho)):
        tot_ll = np.zeros(len(idx))
        mean_t, var_t = np.zeros(len(idx)), np.zeros(len(idx))
        over = np.zeros((len(idx), len(LINES)))
        mass_lost, hm, am, corr_i = [], np.zeros(len(idx)), np.zeros(len(idx)), []
        for n, i in enumerate(idx):
            P, mass = cj.joint_pmf(m['home'][0][i], m['home'][1], m['away'][0][i], m['away'][1], r)
            tp = cj.total_pmf(P)
            tot_ll[n] = -np.log(max(tp[int(yt[n])], 1e-300))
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
                     'pred_total_mean_sd': float(mean_t.std()), 'corr_pred_obs': ce.corr(mean_t, yt),
                     'max_truncated_mass': float(np.max(mass_lost)), 'implied_pearson_corr': float(np.mean(corr_i)),
                     'marginal_mean_gap_home': float(np.abs(hm - m['home'][0][idx]).max()), 'marginal_mean_gap_away': float(np.abs(am - m['away'][0][idx]).max()),
                     'over': {}}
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
    out['rho'] = rho
    out['n_train'], out['n_test'] = int(train_mask.sum()), int(test_mask.sum())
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
    rows = se.build_dataset(se.load(a.matches_tsv), core_ids, years=(2024, 2025, 2026))
    year = np.array([r['year'] for r in rows])
    X = np.array([r['x'] for r in rows])
    Y = {s: np.array([r['y'][s] for r in rows], float) for s in ('home', 'away')}
    idx = np.arange(len(rows))

    y24 = np.where(year == 2024)[0]
    cut = y24[int(len(y24) * 0.7)]
    rho_dev = oos_rho(X, Y, (year == 2024) & (idx < cut), (year == 2024) & (idx >= cut))
    rho_fin = oos_rho(X, Y, year == 2024, year == 2025)
    res = {'dev_2025_26': evaluate(X, Y, year == 2024, year == 2025, rho_dev),
           'final_2026_27': evaluate(X, Y, np.isin(year, (2024, 2025)), year == 2026, rho_fin)}
    res['seconds'] = round(time.perf_counter() - t0, 1)
    with open(a.out, 'w', encoding='utf-8') as f:
        json.dump(res, f, indent=1)
    print(json.dumps({'rho_dev': rho_dev, 'rho_final': rho_fin, 'seconds': res['seconds']}))


if __name__ == '__main__':
    main()
