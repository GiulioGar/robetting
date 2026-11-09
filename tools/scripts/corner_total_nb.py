"""
Step 94 — direct negative-binomial model of TOTAL corners (home + away), compared with the Step 83/84 NB + Gaussian copula.

One experiment, no tuning: same 21 features, same preprocessing (train median / mean / scale), same NB2 fit (L2 alpha=1.0, log link,
one global dispersion) as corner_experiment.fit_nb, only the target changes to home_corners + away_corners. Fixed split of Step 83:
train = 2024/25, evaluation = 2025/26 on the very same matches as the copula model (fitted here with the unchanged Step 83/84 code).
2026/27 is not used. The two models are NOT combined.

Usage:
  py -3 tools/scripts/corner_total_nb.py --matches-tsv M.tsv --competitions-tsv C.tsv --out R.json
"""
import argparse
import csv
import json
import time

import numpy as np
from scipy.stats import nbinom, rankdata

import corner_experiment as ce
import corner_joint as cj

TRAIN_YEARS, TEST_YEARS = (ce.TRAIN_YEAR,), (ce.TEST_YEAR,)


def total_nb_cdf(k, mu, phi):
    r = 1.0 / phi
    return nbinom.cdf(k, r, r / (r + mu))


def spread(a):
    return {'sd': float(a.std()), 'min': float(a.min()), 'max': float(a.max()),
            'p10_50_90': [float(v) for v in np.percentile(a, [10, 50, 90])]}


def ranking(mu, y):
    order = np.argsort(mu)
    q = [float(y[c].mean()) for c in np.array_split(order, 5)]
    rho_s = float(np.corrcoef(rankdata(mu), rankdata(y))[0, 1])
    return {'pearson': ce.corr(mu, y), 'spearman': rho_s, 'quintile_obs_mean': q, 'q5_minus_q1': q[-1] - q[0]}


def run(rows):
    fm = ce.fit_marginals(rows, train_years=TRAIN_YEARS, test_years=TEST_YEARS)
    tr, te, Y = fm['tr'], fm['te'], fm['Y']
    yt_all = Y['home'] + Y['away']

    # same preprocessing as fit_marginals (train-only statistics)
    X = fm['X']
    med = np.nanmedian(X[tr], axis=0)
    Xi = np.where(np.isnan(X), med, X)
    mean, sd = Xi[tr].mean(axis=0), Xi[tr].std(axis=0)
    sd[sd == 0] = 1.0
    Z = (Xi - mean) / sd
    w, b, phi_t = ce.fit_nb(Z[tr], yt_all[tr])
    mu_dir = np.exp(Z @ w + b)

    # copula model (unchanged Step 83/84 code): rho on train only
    mh, ma = fm['mus']['home']['nb'], fm['mus']['away']['nb']
    ph, pa = fm['phis']['home']['nb'], fm['phis']['away']['nb']
    rho = cj.fit_rho(Y['home'][tr], Y['away'][tr], mh[tr], ph, ma[tr], pa)

    idx = np.where(te)[0]
    y = yt_all[idx]
    over_c = np.zeros((len(idx), len(cj.THRESHOLDS)))
    ll_c = np.zeros(len(idx))
    for n, i in enumerate(idx):
        P, _ = cj.joint_pmf(mh[i], ph, ma[i], pa, rho)
        tp = cj.total_pmf(P)
        over_c[n] = cj.over_probs(tp)
        ll_c[n] = -np.log(max(tp[int(y[n])], 1e-300))
    mu_c = (mh + ma)[idx]
    mu_d = mu_dir[idx]
    ll_d = -ce.nb_logpmf(y, mu_d, phi_t)
    # reference: constant total-mean NB (train mean, own dispersion)
    base_mu = np.full(len(idx), yt_all[tr].mean())
    phi_b = ce.fit_nb_dispersion(yt_all[tr], np.full(tr.sum(), yt_all[tr].mean()))
    ll_b = -ce.nb_logpmf(y, base_mu, phi_b)

    out = {'n_train': int(tr.sum()), 'n_test': int(te.sum()), 'rho_copula': rho, 'phi_total_direct': phi_t,
           'total_logloss': {'copula': float(ll_c.mean()), 'direct_nb': float(ll_d.mean()), 'constant_nb': float(ll_b.mean()),
                             'direct_minus_copula': float((ll_d - ll_c).mean()),
                             'ci95': cj.paired_ci(ll_d - ll_c), 'direct_better_share': float((ll_d < ll_c).mean())},
           'mae_of_mean': {'copula': float(np.abs(y - mu_c).mean()), 'direct_nb': float(np.abs(y - mu_d).mean()),
                           'constant': float(np.abs(y - y.mean()).mean())},
           'pred_mean_spread': {'copula': spread(mu_c), 'direct_nb': spread(mu_d)},
           'observed': {'mean': float(y.mean()), 'sd': float(y.std())},
           'ranking': {'copula': ranking(mu_c, y), 'direct_nb': ranking(mu_d, y)},
           'corr_direct_vs_copula_mean': ce.corr(mu_c, mu_d), 'over': {}}
    for k, t in enumerate(cj.THRESHOLDS):
        yo = (y > t).astype(float)
        p_d = 1.0 - total_nb_cdf(int(np.floor(t)), mu_d, phi_t)
        p_c = over_c[:, k]
        pd_, pc_ = np.clip(p_d, 1e-12, 1 - 1e-12), np.clip(p_c, 1e-12, 1 - 1e-12)
        ll = lambda p: -(yo * np.log(p) + (1 - yo) * np.log(1 - p))
        d_ll, d_br = ll(pd_) - ll(pc_), (pd_ - yo) ** 2 - (pc_ - yo) ** 2
        out['over'][str(t)] = {'copula': cj.binary_metrics(p_c, yo), 'direct_nb': cj.binary_metrics(p_d, yo),
                               'delta_logloss_direct_minus_copula': {'mean': float(d_ll.mean()), 'ci95': cj.paired_ci(d_ll)},
                               'delta_brier_direct_minus_copula': {'mean': float(d_br.mean()), 'ci95': cj.paired_ci(d_br)},
                               'pred_p_sd': {'copula': float(p_c.std()), 'direct_nb': float(p_d.std())}}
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
    res = run(ce.build_dataset(ce.load_matches(a.matches_tsv), core_ids))
    res['seconds'] = round(time.perf_counter() - t0, 1)
    with open(a.out, 'w', encoding='utf-8') as f:
        json.dump(res, f, indent=1)
    print(json.dumps(res, indent=1))


if __name__ == '__main__':
    main()
