"""
Step 120 — export the versioned YELLOW CARDS artifact (+ golden fixture) from the configuration frozen in Steps 113-119.

No new choices: model C features (yellows history + fouls history, yellows_experiment.FEATS_C, 23 features), corrected NULL/0 data rule of
yellows_v1_experiment.classify (recorded + inferred_zero are the only valid yellow observations, in targets and windows), Poisson-regression mean with
L2 alpha = 1.0 on standardised features (train-only median / mean / scale), individual distribution Binomial(N, mu/N) with ONE integer N per side estimated on
the training rows by yellows_v1_experiment.fit_N, totals = exact convolution of the two independent binomial pmfs (no copula, Step 119).
Trained ONCE on 2024/25 + 2025/26 (valid rows only). 2026/27 is used for no parameter; a few 2026/27 matches only feed the golden fixture.

The script aborts if the training does not reproduce the frozen Step 119 values (3507 rows, N = 20 home / 26 away).

Golden: Python feature vectors of real matches (null = missing) with scipy reference outputs (binomial pmfs, convolution, Over probabilities, truncated mass),
plus `feature_check` (more real matches, features only) and, OUTSIDE the repository, a state file used for the live PHP/Python classification parity check.

Usage:
  py -3 tools/scripts/yellows_export_artifact.py --matches-tsv M118.tsv --competitions-tsv C.tsv \
      --artifact tools/models/yellows_binomial_v1.json --golden tests/Fixtures/yellows_golden.json --states-out states.json
"""
import argparse
import bisect
import csv
import datetime
import json
from collections import defaultdict

import numpy as np
from scipy.stats import binom

import corner_experiment as ce
import yellows_experiment as ye
import yellows_v1_experiment as yv

TRAIN_YEARS = (2024, 2025)
MODEL_VERSION = '1.0.0'
EXPECTED = {'n_train': 3507, 'N': {'home': 20, 'away': 26}}
TEAM_LINES = (1.5, 2.5, 3.5)
TOTAL_LINES = (2.5, 3.5, 4.5, 5.5, 6.5)


def reference(mu_h, N_h, mu_a, N_a):
    ph = binom.pmf(np.arange(N_h + 1), N_h, mu_h / N_h)
    pa = binom.pmf(np.arange(N_a + 1), N_a, mu_a / N_a)
    tot = np.convolve(ph, pa)
    under = lambda pmf, t: float(pmf[:int(np.floor(t)) + 1].sum())
    return {'mu_home': float(mu_h), 'mu_away': float(mu_a), 'expected_total': float(mu_h + mu_a),
            'home_over': {str(t): 1.0 - under(ph, t) for t in TEAM_LINES}, 'away_over': {str(t): 1.0 - under(pa, t) for t in TEAM_LINES},
            'total_over': {str(t): 1.0 - under(tot, t) for t in TOTAL_LINES},
            'mass': {'home': float(ph.sum()), 'away': float(pa.sum()), 'total': float(tot.sum())},
            'home_pmf': [float(x) for x in ph], 'away_pmf': [float(x) for x in pa], 'total_pmf': [float(x) for x in tot]}


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--matches-tsv', required=True)
    ap.add_argument('--competitions-tsv', required=True)
    ap.add_argument('--artifact', required=True)
    ap.add_argument('--golden', required=True)
    ap.add_argument('--states-out', required=True)
    a = ap.parse_args()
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
    Y = {s: np.array([(yv.yellow_value(m, 'new') or (np.nan, np.nan))[i] for m in cand], float) for i, s in enumerate(('home', 'away'))}
    valid = ~np.isnan(Y['home'])
    tr = np.isin(year, TRAIN_YEARS) & valid
    assert int(tr.sum()) == EXPECTED['n_train'], f"training rows {int(tr.sum())} != {EXPECTED['n_train']}"

    med = np.nanmedian(X[tr], axis=0)
    Xi = np.where(np.isnan(X), med, X)
    mean, sd = Xi[tr].mean(axis=0), Xi[tr].std(axis=0)
    sd[sd == 0] = 1.0
    Z = (Xi - mean) / sd
    models, mus = {}, {}
    for side in ('home', 'away'):
        w, b = ye.fit_poisson(Z[tr], Y[side][tr], yv.ALPHA)
        mu = np.exp(Z @ w + b)
        N, ll, info = yv.fit_N(Y[side][tr], mu[tr])
        assert N == EXPECTED['N'][side], f'{side}: N {N} != {EXPECTED["N"][side]}'
        models[side] = {'alpha': yv.ALPHA, 'intercept': float(b), 'coefficients': [float(v) for v in w], 'n': int(N), 'train_loglik_at_n': ll,
                        'n_search': {'min': info['grid_min'], 'max': info['grid_max']}}
        mus[side] = mu

    art = {'model_key': 'yellows_binomial', 'model_version': MODEL_VERSION, 'trained_years': list(TRAIN_YEARS), 'training_matches': int(tr.sum()),
           'trained_at': datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'), 'status': 'experimental',
           'algorithm': 'Poisson-regression mean (log link, L2 alpha 1.0 on standardised features) of yellow cards received per side, individual distribution '
                        'Binomial(N, mu/N) with N = 20 home / 26 away estimated on the training rows only; totals = exact convolution of the two independent binomial pmfs (no copula)',
           'features': ye.FEATS_C,
           'feature_definition': {'windows': list(ye.WINDOWS),
                                  'note': 'last N finished matches of the team in ANY competition strictly before kickoff (the window is cut BEFORE filtering); a match is a valid '
                                          'yellow observation only when its state is recorded or inferred_zero (inferred_zero = 0-0); disputed and missing matches are skipped; '
                                          'yf = yellows received by the team, ya = yellows received by the opponents in the team\'s previous matches (provoked), ny* = valid matches '
                                          'in the window; ff / fa = fouls committed / suffered over the window matches with fouls of BOTH teams; lg_* = competition-season mean of '
                                          'home / away yellows over earlier valid matches, lg_n their number; averages are null when no match of the window is valid'},
           'state_rule': {'recorded': 'both yellow values explicit (0 included) and no contradiction',
                          'inferred_zero': 'both NULL, statistics payload present with explicit null "Yellow Cards" for both teams, fouls present for both teams, events acquired '
                                           '(events_fetched_at set and >=1 event), zero yellow events with a player id (staff yellows are not player yellows), player statistics '
                                           '(when present) with cards_yellow sum 0',
                          'disputed': 'explicit values with a contradiction: total 0 with >=1 player-attributable yellow event (events acquired), total 0 with player-statistics '
                                      'yellows > 0, or player-attributable yellow events > statistics total',
                          'missing': 'everything else (no statistics row, a single NULL side, both NULL without sufficient evidence)'},
           'imputer': {'strategy': 'median', 'values': [float(v) for v in med]},
           'scaler': {'mean': [float(v) for v in mean], 'scale': [float(v) for v in sd]},
           'home_model': models['home'], 'away_model': models['away'], 'team_lines': list(TEAM_LINES), 'total_lines': list(TOTAL_LINES),
           'known_limits': 'Steps 113-119: weak discrimination (corr ~0.12-0.14 on 2025/26), no referee data; the independent convolution under-estimates the total variance '
                           '(~11%) and the high-total tail because the residual home/away dependence (rho ~0.18) is ignored; 2026/27 diagnostics only, no correction applied.'}
    with open(a.artifact, 'w', encoding='utf-8') as f:
        json.dump(art, f, indent=1)

    # ---- golden cases (2026/27 targets: outside the training) ----
    team = defaultdict(list)
    for m in matches:
        team[m['home']].append((m['ko'], m['id']))
        team[m['away']].append((m['ko'], m['id']))
    by_id = {m['id']: m for m in matches}

    def window(tid, ko, n=10):
        lst = team[tid]
        hi = bisect.bisect_left([e[0] for e in lst], ko)
        return [e[1] for e in lst[:hi][-n:]]

    te_idx = [i for i in range(len(cand)) if year[i] == 2026]
    ni = {k: ye.FEATS_C.index(k) for k in ('h_ny10', 'a_ny10')}

    def states_in(i):
        m = cand[i]
        ids = window(m['home'], m['ko']) + window(m['away'], m['ko'])
        return [by_id[j]['state'] for j in ids]

    picked = {}
    for i in te_idx:                                                   # complete history, every feature present, a clean window
        st = states_in(i)
        if not np.isnan(X[i]).any() and X[i][ni['h_ny10']] == 10 and X[i][ni['a_ny10']] == 10 and set(st) == {'recorded'}:
            picked['complete'] = i
            break
    for i in te_idx:
        if any(s == 'inferred_zero' for s in states_in(i)) and 'inferred_zero_in_window' not in picked and not np.isnan(X[i]).any():
            picked['inferred_zero_in_window'] = i
    for i in te_idx:
        if any(s == 'disputed' for s in states_in(i)) and 'disputed_in_window' not in picked and not np.isnan(X[i]).any():
            picked['disputed_in_window'] = i
    short = [(min(X[i][ni['h_ny10']], X[i][ni['a_ny10']]), i) for i in te_idx if min(X[i][ni['h_ny10']], X[i][ni['a_ny10']]) > 0]
    picked['incomplete_history'] = min(short)[1]
    nan_count = np.array([np.isnan(X[i]).sum() for i in te_idx])
    picked['most_missing'] = te_idx[int(np.argmax(nan_count))]
    picked['last_2026'] = te_idx[-1]
    cases = []
    for label, i in picked.items():
        mu_h = float(np.exp(Z[i] @ np.array(models['home']['coefficients']) + models['home']['intercept']))
        mu_a = float(np.exp(Z[i] @ np.array(models['away']['coefficients']) + models['away']['intercept']))
        cases.append({'label': label, 'match_id': int(cand[i]['id']), 'features': [None if np.isnan(v) else float(v) for v in X[i]],
                      'window_states': {'home_team': [by_id[j]['state'] for j in window(cand[i]['home'], cand[i]['ko'])],
                                        'away_team': [by_id[j]['state'] for j in window(cand[i]['away'], cand[i]['ko'])]},
                      'expected': reference(mu_h, models['home']['n'], mu_a, models['away']['n'])})
    sel = np.where(np.isin(year, (2025, 2026)))[0]
    spread = list(sel[np.linspace(0, len(sel) - 1, 40).astype(int)])
    extra = [i for i in np.argsort(-np.isnan(X).sum(axis=1)) if year[i] >= 2025][:5]
    ids_all = list(dict.fromkeys(spread + extra + list(picked.values())))
    check = [{'match_id': int(cand[i]['id']), 'features': [None if np.isnan(v) else float(v) for v in X[i]]} for i in ids_all]
    with open(a.golden, 'w', encoding='utf-8') as f:
        json.dump({'artifact_model_version': MODEL_VERSION, 'cases': cases, 'feature_check': check}, f, indent=1)
    with open(a.states_out, 'w', encoding='utf-8') as f:
        json.dump({str(m['id']): m['state'] for m in matches}, f)
    print(json.dumps({'n_train': int(tr.sum()), 'N': {k: v['n'] for k, v in models.items()}, 'cases': [(c['label'], c['match_id']) for c in cases],
                      'case_missing': [sum(v is None for v in c['features']) for c in cases], 'feature_check': len(check),
                      'case_window_state_counts': [{k: {s: v.count(s) for s in set(v)} for k, v in c['window_states'].items()} for c in cases]}))


if __name__ == '__main__':
    main()
