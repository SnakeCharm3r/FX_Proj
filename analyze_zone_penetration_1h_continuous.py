#!/usr/bin/env python3
"""
1H zone deep-penetration analysis on a CONTINUOUS broker bar series.

Unlike the per-day version, all archived 1H bars are merged into one timeline
so zones persist across sessions/days until invalidated - matching how the
app's zone services actually hold state.
"""

import json
import gzip
import os
import statistics
from pathlib import Path
from datetime import datetime
from collections import defaultdict

DATA_ROOT = Path("/var/www/FX_Proj/laravel-app/storage/app/private/research/clusterdelta/GC")
TF = '1h'
TF_SECONDS = 3600

ZONE_WICK_MIN_RATIO = 0.20
ZONE_DEPARTURE_BARS = 5
ZONE_DEPARTURE_MIN = 0.5
MIN_ZONE_DEPTH = 0.5
DEPTH_ATR_MULT = 0.25
PENETRATION_MIN_PCT = 0.30
REVERSAL_BARS = 5
REVERSAL_MIN_MULT = 0.5
ZONE_MERGE_TOLERANCE = 0.3
ZONE_MERGE_BARS = 24          # merge same-price zones within ~1 day
ZONE_MAX_AGE_BARS = 24 * 30   # expire zones after ~30 days untouched
REARM_BARS = 24
WARMUP_BARS = 20


def load_gzipped_json(filepath):
    with gzip.open(filepath, 'rt') as f:
        return json.load(f)


def load_all_bars():
    """Merge every archived day into one deduplicated, time-sorted series."""
    by_time = {}
    n_files = 0
    for day_dir in sorted(DATA_ROOT.glob(f'{TF}/*/broker')):
        for bf in sorted(os.listdir(day_dir)):
            if not bf.endswith('.json.gz'):
                continue
            try:
                bar = load_gzipped_json(day_dir / bf)['bar']
                by_time[bar['time']] = bar   # later file wins on conflict
                n_files += 1
            except Exception as e:
                print(f"  Error loading {bf}: {e}")
    bars = [by_time[t] for t in sorted(by_time)]
    print(f"Loaded {len(bars)} unique 1H bars from {n_files} files "
          f"({datetime.fromtimestamp(bars[0]['time']):%Y-%m-%d} .. "
          f"{datetime.fromtimestamp(bars[-1]['time']):%Y-%m-%d})")
    return bars


def detect_zones(bars):
    zones = []
    for i in range(WARMUP_BARS, len(bars) - ZONE_DEPARTURE_BARS - REVERSAL_BARS):
        origin = bars[i]
        range_size = origin['high'] - origin['low']
        if range_size <= 0:
            continue
        body_top = max(origin['open'], origin['close'])
        body_bottom = min(origin['open'], origin['close'])
        wick_top = origin['high'] - body_top
        wick_bottom = body_bottom - origin['low']
        wick_ratio = max(wick_top, wick_bottom) / range_size
        if wick_ratio < ZONE_WICK_MIN_RATIO:
            continue

        if wick_bottom > wick_top:
            ztype, zlow, zhigh = 'DEMAND', origin['low'], body_bottom
        else:
            ztype, zlow, zhigh = 'SUPPLY', body_top, origin['high']

        confirmed, strength = False, 0
        for j in range(1, ZONE_DEPARTURE_BARS + 1):
            nxt = bars[i + j]
            if ztype == 'DEMAND' and nxt['close'] > zhigh:
                confirmed, strength = True, max(strength, (nxt['close'] - zhigh) / range_size)
                break
            if ztype == 'SUPPLY' and nxt['close'] < zlow:
                confirmed, strength = True, max(strength, (zlow - nxt['close']) / range_size)
                break

        if confirmed and strength > ZONE_DEPARTURE_MIN:
            zones.append({'type': ztype, 'low': zlow, 'high': zhigh,
                          'origin_time': origin['time'], 'origin_idx': i,
                          'depth': zhigh - zlow, 'wick_ratio': wick_ratio,
                          'departure_strength': strength,
                          'range_size': range_size})
    return zones


def dedup_zones(zones):
    zones = sorted(zones, key=lambda z: (z['type'], z['origin_time']))
    kept = []
    for z in zones:
        merged = False
        for k in kept:
            overlap = (k['low'] <= z['high'] + ZONE_MERGE_TOLERANCE and
                       k['high'] >= z['low'] - ZONE_MERGE_TOLERANCE)
            if (k['type'] == z['type'] and overlap and
                    abs(k['origin_time'] - z['origin_time']) <= ZONE_MERGE_BARS * TF_SECONDS):
                if z['departure_strength'] * z['depth'] > k['departure_strength'] * k['depth']:
                    k.update(z)
                k['low'] = min(k['low'], z['low'])
                k['high'] = max(k['high'], z['high'])
                k['depth'] = k['high'] - k['low']
                merged = True
                break
        if not merged:
            kept.append(dict(z))
    return kept


def filter_zones(zones, bars):
    ranges = [b['high'] - b['low'] for b in bars]
    med_range = statistics.median(ranges) if ranges else 0
    threshold = max(MIN_ZONE_DEPTH, med_range * DEPTH_ATR_MULT if med_range else 0)
    return [z for z in zones if z['depth'] >= threshold], threshold, med_range


def analyze_penetrations(bars, zones):
    penetrations = []
    n = len(bars)
    for zi, zone in enumerate(zones):
        zlow, zhigh, zdepth, ztype = zone['low'], zone['high'], zone['depth'], zone['type']
        start = zone['origin_idx'] + 1
        end = min(n - REVERSAL_BARS - 1, zone['origin_idx'] + ZONE_MAX_AGE_BARS)
        armed, since = True, 0

        for i in range(start, end + 1):
            bar = bars[i]

            exited = bar['close'] > zhigh if ztype == 'DEMAND' else bar['close'] < zlow
            since += 1
            if not armed and (exited or since >= REARM_BARS):
                armed, since = True, 0

            if ztype == 'DEMAND':
                penetrated = zlow <= bar['low'] < zhigh
                pdepth = (zhigh - bar['low']) / zdepth if penetrated else 0
            else:
                penetrated = zlow < bar['high'] <= zhigh
                pdepth = (bar['high'] - zlow) / zdepth if penetrated else 0

            if not penetrated or pdepth < PENETRATION_MIN_PCT or not armed:
                continue

            future = []
            for j in range(1, REVERSAL_BARS + 1):
                nxt = bars[i + j]
                future.append((nxt['close'] - bar['close']) if ztype == 'DEMAND'
                              else (bar['close'] - nxt['close']))

            avg_f = statistics.mean(future)
            max_f = max(future)
            reversed_ = avg_f > 0 and max_f > zdepth * REVERSAL_MIN_MULT

            armed, since = False, 0
            penetrations.append({
                'reversed': reversed_,
                'zone_id': zi, 'zone_type': ztype,
                'zone_low': zlow, 'zone_high': zhigh, 'zone_depth': zdepth,
                'zone_origin': datetime.fromtimestamp(zone['origin_time']).isoformat(),
                'zone_age_hours': i - zone['origin_idx'],
                'penetration_time': datetime.fromtimestamp(bar['time']).isoformat(),
                'penetration_timestamp': bar['time'],
                'penetration_depth_pct': pdepth * 100,
                'penetration_price': bar['close'],
                'avg_future_change': avg_f, 'max_future_change': max_f,
            })
    return penetrations


def month_of(ts):
    return datetime.fromtimestamp(ts).strftime('%Y-%m')


def main():
    bars = load_all_bars()
    print("=" * 80)

    raw = detect_zones(bars)
    deduped = dedup_zones(raw)
    zones, thr, med = filter_zones(deduped, bars)
    print(f"Zones: raw={len(raw)} deduped={len(deduped)} "
          f"depth-filtered={len(zones)} (threshold={thr:.2f}, med 1H range={med:.2f})")

    pens = analyze_penetrations(bars, zones)
    dem = [p for p in pens if p['zone_type'] == 'DEMAND']
    sup = [p for p in pens if p['zone_type'] == 'SUPPLY']

    print(f"\nDeep zone touches: {len(pens)} (demand={len(dem)}, supply={len(sup)})")

    # Baseline unconditional 5h move
    base = [bars[i + REVERSAL_BARS]['close'] - bars[i]['close']
            for i in range(len(bars) - REVERSAL_BARS - 1)]
    print(f"Baseline all-bars {REVERSAL_BARS}h move: mean={statistics.mean(base):.2f} "
          f"median={statistics.median(base):.2f}")

    # Per-month breakdown
    months = defaultdict(lambda: {'demand': [], 'supply': []})
    for p in pens:
        months[month_of(p['penetration_timestamp'])][p['zone_type'].lower()].append(p)

    print(f"\n{'Month':<8} {'D touches':>9} {'D rev%':>7} {'D exp':>7} "
          f"{'S touches':>10} {'S rev%':>7} {'S exp':>7}")
    print("-" * 70)
    for m in sorted(months):
        d, s = months[m]['demand'], months[m]['supply']
        def stats(arr):
            if not arr:
                return 0, 0, 0
            rev = sum(1 for p in arr if p['reversed'])
            exp = statistics.mean(p['avg_future_change'] for p in arr)
            return len(arr), 100 * rev / len(arr), exp
        nd, rd, ed = stats(d)
        ns, rs, es = stats(s)
        print(f"{m:<8} {nd:>9} {rd:>6.0f}% {ed:>7.2f} {ns:>10} {rs:>6.0f}% {es:>7.2f}")

    # Overall per-type stats
    print("\n" + "=" * 80)
    for key, label in (('demand', 'DEMAND'), ('supply', 'SUPPLY')):
        arr = dem if key == 'demand' else sup
        if not arr:
            continue
        rev = [p for p in arr if p['reversed']]
        notrev = [p for p in arr if not p['reversed']]
        print(f"\n{label}: touches={len(arr)} reversed={len(rev)} ({100*len(rev)/len(arr):.0f}%)")
        for name, sub in (('  reversed  ', rev), ('  not-rev   ', notrev)):
            if sub:
                futs = [p['avg_future_change'] for p in sub]
                print(f"{name}: n={len(sub)} avg_fwd={statistics.mean(futs):.2f} "
                      f"median_fwd={statistics.median(futs):.2f} "
                      f"avg_depth={statistics.mean(p['penetration_depth_pct'] for p in sub):.0f}%")
        print(f"  expectancy/touch: {statistics.mean(p['avg_future_change'] for p in arr):.2f}")
        ages = [p['zone_age_hours'] for p in arr]
        print(f"  zone age at touch: median={statistics.median(ages):.0f}h "
              f"mean={statistics.mean(ages):.0f}h max={max(ages)}h")

    out = Path("/var/www/FX_Proj/research/opportunity-audit/zone_penetration_1h_continuous.json")
    with open(out, 'w') as f:
        json.dump({'penetrations': pens, 'zones': [{k: v for k, v in z.items() if k != 'origin_idx'} for z in zones],
                   'params': {'wick_min': ZONE_WICK_MIN_RATIO, 'departure_bars': ZONE_DEPARTURE_BARS,
                              'penetration_min_pct': PENETRATION_MIN_PCT, 'reversal_bars': REVERSAL_BARS,
                              'zone_max_age_bars': ZONE_MAX_AGE_BARS, 'depth_threshold': thr}}, f, indent=2)
    print(f"\nSaved: {out}")


if __name__ == "__main__":
    main()
