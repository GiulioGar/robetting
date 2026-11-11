"""
Step 119 — distribution of TOTAL yellow cards of a match: independent binomial convolution vs binomial marginals + discrete Gaussian copula (offline only).

Everything individual is frozen from Step 118 (yellows_v1_experiment.py): model C features, Poisson-regression mean with alpha = 1.0, corrected NULL/0 data rule
(recorded + inferred_zero are the only valid yellow observations, in targets AND in windows), Binomial(N, mu/N) marginals with ONE integer N per side estimated on
the training rows only (yellows_v1_experiment.fit_N). The copula machinery is corner_joint's (bivariate-normal cell probabilities on the same fixed trapezoid grid);
only the marginal cdf is the binomial one.

  A  independent : exact convolution of the two binomial pmfs
  B  copula      : rho = ML on OUT-OF-SAMPLE marginals of the training period (model + N fitted on the earlier part, scored on the later part); no test match used

  dev   : fit 2024/25 (rho from the last 30% of 2024/25 scored by a model + N fitted on the first 70%)      -> test 2025/26
  final : fit 2024/25 + 2025/26, N RE-ESTIMATED on that training only (rho from 2025/26 scored by the 2024/25 model) -> test 2026/27 (diagnostic only, already examined)

The 2026/27 diagnostic is reported on the corrected sample (disputed matches excluded) and, as a sensitivity, with the disputed matches added at their recorded
statistics values. Residual dependence = correlation of Pearson residuals (y - mu) / sqrt(mu (1 - mu/N)) of the out-of-sample marginals, next to the raw correlation.

Usage: py -3 tools/scripts/yellows_joint.py --matches-tsv M118.tsv --competitions-tsv C.tsv --out R.json
"""
import argparse
import csv
import json
import time

import numpy as np
from scipy.optimize import minimize_scalar
from scipy.stats import binom

import corner_experiment as ce
import corner_joint as cj
import yellows_experiment as ye
import yellows_v1_experiment as yv

LINES = (2.5, 3.5, 4.5, 5.5, 6.5)
K_TAB = 31                      # joint table 0..31 per side: >= every N (the binomial support is finite), so no tail is cut
SIDES = ('home', 'away')


def bcdf(k, mu, N):
    return binom.cdf(k, N, np.minimum(mu / N, 1.0))


def copula_loglik(yh, ya, mu_h, N_h, mu_a, N_a, rho):
    fh1, fh0 = bcdf(yh, mu_h, N_h), bcdf(yh - 1, mu_h, N_h)
    fa1, fa0 = bcdf(ya, mu_a, N_a), bcdf(ya - 1, mu_a, N_a)
    a1, a0, b1, b0 = cj._u_to_z(fh1), cj._u_to_z(fh0), cj._u_to_z(fa1), cj._u_to_z(fa0)
    n = len(yh)
    C = cj.bvn_cdf_paired(np.concatenate([a1, a0, a1, a0]), np.concatenate([b1, b1, b0, b0]), rho)
    p = C[:n] - C[n:2 * n] - C[2 * n:3 * n] + C[3 * n:]
    return float(np.log(np.maximum(p, 1e-300)).sum())


def fit_rho(yh, ya, mu_h, N_h, mu_a, N_a):
    res = minimize_scalar(lambda r: -copula_loglik(yh, ya, mu_h, N_h, mu_a, N_a, r), bounds=cj.RHO_BOUNDS, method='bounded', options={'xatol': 1e-3})
    return float(res.x)


def joint_pmf(mu_h, N_h, mu_a, N_a, rho, k=K_TAB):
    """(k+1)x(k+1) joint pmf of the copula and its mass BEFORE renormalisation (the caller reports it)."""
    ks = np.arange(-1, k + 1)
    a, b = cj._u_to_z(bcdf(ks, mu_h, N_h)), cj._u_to_z(bcdf(ks, mu_a, N_a))
    cum = cj._cum_integral(b, rho)
    pos = (np.clip(a, cj.X_LO, cj.X_HI) - cj.X_LO) / cj.DX
    i0 = np.minimum(np.floor(pos).astype(int), len(cj._X) - 2)
    fr = pos - i0
    C = (cum[:, i0] * (1 - fr) + cum[:, i0 + 1] * fr).T
    P = np.maximum(C[1:, 1:] - C[:-1, 1:] - C[1:, :-1] + C[:-1, :-1], 0.0)
    mass = float(P.sum())
    return P / mass, mass


def indep_total(mu_h, N_h, mu_a, N_a):
    ph = binom.pmf(np.arange(N_h + 1), N_h, mu_h / N_h)
    pa = binom.pmf(np.arange(N_a + 1), N_a, mu_a / N_a)
    return np.convolve(ph, pa), ph, pa


def fit_side(X, y, fit_mask):
    """Frozen Step 118 recipe on `fit_mask`: standardise, Poisson mean (alpha 1.0), N by training likelihood. Returns mu for every row and N."""
    Z = yv.prep(X, fit_mask)
    w, b = ye.fit_poisson(Z[fit_mask], y[fit_mask], yv.ALPHA)
    mu = np.exp(Z @ w + b)
    N, _, info = yv.fit_N(y[fit_mask], mu[fit_mask])
    return mu, N, info


def oos_dependence(X, Y, fit_mask, val_mask):
    fits = {s: fit_side(X, Y[s], fit_mask) for s in SIDES}
    mu = {s: np.minimum(fits[s][0][val_mask], fits[s][1] - 1e-6) for s in SIDES}
    yv_ = {s: Y[s][val_mask] for s in SIDES}
    rho = fit_rho(yv_['home'], yv_['away'], mu['home'], fits['home'][1], mu['away'], fits['away'][1])
    res = {s: (yv_[s] - mu[s]) / np.sqrt(mu[s] * (1 - mu[s] / fits[s][1])) for s in SIDES}
    return rho, {'n': int(val_mask.sum()), 'N_fit': {s: fits[s][1] for s in SIDES}, 'raw_corr_home_away': ce.corr(yv_['home'], yv_['away']),
                 'residual_pearson_corr': ce.corr(res['home'], res['away']), 'rho_copula': rho}


def evaluate(X, Y, train_mask, test_mask, rho):
    fits = {s: fit_side(X, Y[s], train_mask) for s in SIDES}
    N = {s: fits[s][1] for s in SIDES}
    idx = np.where(test_mask)[0]
    yt = Y['home'][idx] + Y['away'][idx]
    out, store = {'N': N, 'rho': rho, 'n_train': int(train_mask.sum()), 'n_test': int(len(idx))}, {}
    mu = {s: np.minimum(fits[s][0][idx], N[s] - 1e-6) for s in SIDES}
    for name in ('A_independent', 'B_copula'):
        tot_ll, mean_t, var_t = np.zeros(len(idx)), np.zeros(len(idx)), np.zeros(len(idx))
        over = np.zeros((len(idx), len(LINES)))
        mass_dev, marg_err, mean_gap, corr_i, sum_dev = [], [], [], [], []
        for n in range(len(idx)):
            if name == 'A_independent':
                tp, ph, pa = indep_total(mu['home'][n], N['home'], mu['away'][n], N['away'])
                mass_dev.append(abs(1.0 - tp.sum()))
                marg_err.append(0.0)
                mean_gap.append(0.0)
                corr_i.append(0.0)
            else:
                P, mass = joint_pmf(mu['home'][n], N['home'], mu['away'][n], N['away'], rho)
                tp = np.zeros(2 * P.shape[0] - 1)
                for i in range(P.shape[0]):
                    tp[i:i + P.shape[0]] += P[i]
                mass_dev.append(abs(1.0 - mass))
                ph_t = binom.pmf(np.arange(P.shape[0]), N['home'], mu['home'][n] / N['home'])
                pa_t = binom.pmf(np.arange(P.shape[0]), N['away'], mu['away'][n] / N['away'])
                marg_err.append(max(np.abs(P.sum(1) - ph_t).max(), np.abs(P.sum(0) - pa_t).max()))
                g = np.arange(P.shape[0])
                hm, am = (P.sum(1) * g).sum(), (P.sum(0) * g).sum()
                mean_gap.append(max(abs(hm - mu['home'][n]), abs(am - mu['away'][n])))
                vh, va = (P.sum(1) * (g - hm) ** 2).sum(), (P.sum(0) * (g - am) ** 2).sum()
                corr_i.append(float((np.outer(g - hm, g - am) * P).sum() / np.sqrt(vh * va)))
            t = np.arange(len(tp))
            tot_ll[n] = -np.log(max(tp[int(yt[n])], 1e-300))
            mean_t[n] = (t * tp).sum()
            var_t[n] = ((t - mean_t[n]) ** 2 * tp).sum()
            cdf = np.cumsum(tp)
            over[n] = [1.0 - cdf[int(np.floor(l))] for l in LINES]
        store[name] = {'ll': tot_ll, 'over': over}
        out[name] = {'total_logloss': float(tot_ll.mean()), 'mae_total': float(np.abs(yt - mean_t).mean()), 'pred_total_mean': float(mean_t.mean()),
                     'obs_total_mean': float(yt.mean()), 'pred_total_var': float(var_t.mean() + mean_t.var()), 'obs_total_var': float(yt.var()),
                     'pred_cond_var_mean': float(var_t.mean()), 'mean_sq_resid': float(((yt - mean_t) ** 2).mean()), 'corr_pred_obs': ce.corr(mean_t, yt),
                     'max_abs_mass_deviation_from_1': float(np.max(mass_dev)), 'max_marginal_pmf_error': float(np.max(marg_err)),
                     'max_marginal_mean_gap': float(np.max(mean_gap)), 'implied_pearson_corr': float(np.mean(corr_i)),
                     'over': {}}
        for k, l in enumerate(LINES):
            out[name]['over'][str(l)] = cj.binary_metrics(np.clip(over[:, k], 1e-12, 1 - 1e-12), (yt > l).astype(float))
    d = store['B_copula']['ll'] - store['A_independent']['ll']
    out['delta_total_logloss_B_minus_A'] = {'mean': float(d.mean()), 'ci95': cj.paired_ci(d), 'B_better_share': float((d < 0).mean())}
    out['delta_over'] = {}
    for k, l in enumerate(LINES):
        yo = (yt > l).astype(float)
        pa_, pb_ = (np.clip(store[n]['over'][:, k], 1e-12, 1 - 1e-12) for n in ('A_independent', 'B_copula'))
        ll = lambda p: -(yo * np.log(p) + (1 - yo) * np.log(1 - p))
        dl, db = ll(pb_) - ll(pa_), (pb_ - yo) ** 2 - (pa_ - yo) ** 2
        out['delta_over'][str(l)] = {'logloss': {'mean': float(dl.mean()), 'ci95': cj.paired_ci(dl)}, 'brier': {'mean': float(db.mean()), 'ci95': cj.paired_ci(db)}}
    out['raw_corr_home_away_test'] = ce.corr(Y['home'][idx], Y['away'][idx])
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
    matches = yv.load(a.matches_tsv)
    for m in matches:
        m['state'] = yv.classify(m)
    feats = yv.features(matches, 'new', core_ids)
    cand = [m for m in matches if m['comp'] in core_ids and m['year'] in (2024, 2025, 2026) and m['id'] in feats]
    X = np.array([feats[m['id']] for m in cand])
    year = np.array([m['year'] for m in cand])
    Y = {s: np.array([(yv.yellow_value(m, 'new') or (np.nan, np.nan))[i] for m in cand], float) for i, s in enumerate(SIDES)}
    valid = ~np.isnan(Y['home'])
    # sensitivity sample: disputed matches added with their recorded statistics values
    disputed = np.array([m['state'] == 'disputed' and all(v is not None for v in m['yc']) for m in cand])
    Y_incl = {s: np.where(disputed, np.array([(m['yc'][i] if m['yc'][i] is not None else np.nan) for m in cand], float), Y[s]) for i, s in enumerate(SIDES)}
    idx = np.arange(len(cand))

    y24 = np.where((year == 2024) & valid)[0]
    cut = y24[int(len(y24) * 0.7)]
    rho_dev, dep_dev = oos_dependence(X, Y, (year == 2024) & valid & (idx < cut), (year == 2024) & valid & (idx >= cut))
    rho_fin, dep_fin = oos_dependence(X, Y, (year == 2024) & valid, (year == 2025) & valid)
    res = {'dependence': {'dev': dep_dev, 'final': dep_fin},
           'sample_counts': {str(y): {'valid': int((valid & (year == y)).sum()), 'disputed_excluded': int((disputed & (year == y)).sum())} for y in (2024, 2025, 2026)}}
    res['dev_2025_26'] = evaluate(X, Y, (year == 2024) & valid, (year == 2025) & valid, rho_dev)
    res['final_2026_27_diagnostic'] = evaluate(X, Y, np.isin(year, (2024, 2025)) & valid, (year == 2026) & valid, rho_fin)
    test_incl = (year == 2026) & (valid | disputed)
    res['final_2026_27_diagnostic_incl_disputed'] = evaluate(X, Y_incl, np.isin(year, (2024, 2025)) & valid, test_incl, rho_fin)
    res['final_training_for_v1'] = {'train_years': [2024, 2025], 'n_train': res['final_2026_27_diagnostic']['n_train'], 'N': res['final_2026_27_diagnostic']['N'],
                                    'rho_if_copula_were_used': rho_fin, 'note': 'N re-estimated on 2024/25 + 2025/26 only; nothing taken from 2026/27'}
    res['seconds'] = round(time.perf_counter() - t0, 1)
    with open(a.out, 'w', encoding='utf-8') as f:
        json.dump(res, f, indent=1)
    print(json.dumps({'rho_dev': rho_dev, 'rho_final': rho_fin, 'dep': res['dependence'], 'counts': res['sample_counts'], 'seconds': res['seconds']}))


if __name__ == '__main__':
    main()
