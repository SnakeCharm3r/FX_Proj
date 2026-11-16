#!/usr/bin/env python3
"""
Zone deep-penetration analysis on BROKER candles only (no footprint needed).

Same logic as analyze_zone_penetration_v2.py, but zones are detected from
broker OHLC wicks and penetrations measured on broker bars. Delta/volume are
unavailable (broker bars carry volume=0, delta=0) so those stats are skipped.
"""

import json
import gzip
import os
import statistics
from pathlib import Path
from datetime import datetime

DATA_ROOT = Path("/var/www/FX_Proj/laravel-app/storage/app/private/research/clusterdelta/GC")
TF = '5m'

ZONE_LOOKBACK = 20
ZONE_WICK_MIN_RATIO = 0.20
ZONE_DEPARTURE_BARS = 5
ZONE_DEPARTURE_MIN = 0.5
MIN_ZONE_DEPTH = 0.5
DEPTH_ATR_MULT = 0.25
PENETRATION_MIN_PCT = 0.30
REVERSAL_BARS = 5
REVERSAL_MIN_MULT = 0.5
ZONE_MERGE_TOLERANCE = 0.3
ZONE_MERGE_BARS = 96
REARM_BARS = 24


def load_bars(date_str):
    broker_path = DATA_ROOT / TF / date_str / "broker"
    if not broker_path.is_dir():
        return []
    bars = []
    for bf in sorted(os.listdir(broker_path)):
        if not bf.endswith('.json.gz'):
            continue
        try:
            bars.append(load_gzipped_json(broker_path / bf)['bar'])
        except Exception as e:
            print(f"  Error loading {bf}: {e}")
    return sorted(bars, key=lambda b: b['time'])


def load_gzipped_json(filepath):
    with gzip.open(filepath, 'rt') as f:
        return json.load(f)


def discover_dates():
    return [d.name for d in sorted(DATA_ROOT.glob(f'{TF}/*/'))
            if (d / 'broker').is_dir()]


def detect_zones(bars, lookback=ZONE_LOOKBACK):
    zones = []
    for i in range(lookback, len(bars) - ZONE_DEPARTURE_BARS):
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
            if i + j >= len(bars):
                break
            nxt = bars[i + j]
            if ztype == 'DEMAND' and nxt['close'] > zhigh:
                confirmed, strength = True, max(strength, (nxt['close'] - zhigh) / range_size)
                break
            if ztype == 'SUPPLY' and nxt['close'] < zlow:
                confirmed, strength = True, max(strength, (zlow - nxt['close']) / range_size)
                break

        if confirmed and strength > ZONE_DEPARTURE_MIN:
            zones.append({'type': ztype, 'low': zlow, 'high': zhigh,
                          'origin_time': origin['time'], 'depth': zhigh - zlow,
                          'wick_ratio': wick_ratio, 'departure_strength': strength,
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
                    abs(k['origin_time'] - z['origin_time']) <= ZONE_MERGE_BARS * 300):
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
    for zi, zone in enumerate(zones):
        zlow, zhigh, zdepth, ztype = zone['low'], zone['high'], zone['depth'], zone['type']
        armed, since = True, 0

        for i, bar in enumerate(bars):
            if bar['time'] < zone['origin_time']:
                continue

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
            for j in range(1, REVERSAL_BARS + 2):
                if i + j >= len(bars):
                    break
                nxt = bars[i + j]
                future.append((nxt['close'] - bar['close']) if ztype == 'DEMAND'
                              else (bar['close'] - nxt['close']))
            if len(future) < REVERSAL_BARS:
                continue

            avg_f, max_f = statistics.mean(future[:REVERSAL_BARS]), max(future[:REVERSAL_BARS])
            reversed_ = avg_f > 0 and max_f > zdepth * REVERSAL_MIN_MULT

            armed, since = False, 0
            penetrations.append({
                'reversed': reversed_,
                'zone_id': zi, 'zone_type': ztype, 'zone_low': zlow, 'zone_high': zhigh,
                'zone_depth': zdepth,
                'penetration_time': datetime.fromtimestamp(bar['time']).isoformat(),
                'penetration_timestamp': bar['time'],
                'penetration_depth_pct': pdepth * 100,
                'penetration_price': bar['close'],
                'avg_future_change': avg_f, 'max_future_change': max_f,
                'rvol': bar.get('volume', 0),
            })
    return penetrations


def main():
    dates = discover_dates()
    print(f"Broker-only zone penetration analysis ({TF})")
    print(f"Dates: {len(dates)} ({dates[0]} .. {dates[-1]})")
    print("=" * 80)

    all_pen = {'demand': [], 'supply': [], 'daily_summary': {}}

    for date in dates:
        bars = load_bars(date)
        if len(bars) < ZONE_LOOKBACK + ZONE_DEPARTURE_BARS + REVERSAL_BARS + 10:
            print(f"\n{date}: only {len(bars)} bars, skipping")
            continue

        raw = detect_zones(bars)
        deduped = dedup_zones(raw)
        zones, thr, med = filter_zones(deduped, bars)
        pens = analyze_penetrations(bars, zones)
        dem = [p for p in pens if p['zone_type'] == 'DEMAND']
        sup = [p for p in pens if p['zone_type'] == 'SUPPLY']

        print(f"\n{date}: bars={len(bars)} zones {len(raw)}->{len(deduped)}->{len(zones)} "
              f"(depth>={thr:.2f}) penetrations={len(pens)} (D={len(dem)} S={len(sup)})")

        all_pen['demand'].extend(dem)
        all_pen['supply'].extend(sup)
        all_pen['daily_summary'][date] = {
            'bars': len(bars), 'raw_zones': len(raw), 'zones': len(zones),
            'depth_threshold': round(thr, 3), 'penetrations': len(pens),
            'demand': len(dem), 'supply': len(sup)}

    print("\n" + "=" * 80)
    print("OVERALL SUMMARY")
    print("=" * 80)
    td, ts = len(all_pen['demand']), len(all_pen['supply'])
    print(f"\nTotal deep zone touches: {td + ts} (demand={td}, supply={ts}) over {len(dates)} days")

    # Baseline: unconditional 5-bar forward move for every bar (drift reference)
    base = []
    for date in dates:
        bars = load_bars(date)
        for i in range(len(bars) - REVERSAL_BARS - 1):
            base.append(bars[i + REVERSAL_BARS]['close'] - bars[i]['close'])
    if base:
        print(f"Baseline all-bars {REVERSAL_BARS}-bar move: mean={statistics.mean(base):.2f} "
              f"median={statistics.median(base):.2f}")

    for key, label in (('demand', 'DEMAND'), ('supply', 'SUPPLY')):
        arr = all_pen[key]
        if not arr:
            continue
        rev = [p for p in arr if p['reversed']]
        notrev = [p for p in arr if not p['reversed']]
        print(f"\n{label}: touches={len(arr)} reversed={len(rev)} ({100*len(rev)/len(arr):.0f}%)")
        for name, sub in (('  reversed  ', rev), ('  not-rev   ', notrev)):
            if not sub:
                continue
            futs = [p['avg_future_change'] for p in sub]
            print(f"{name}: n={len(sub)} avg_fwd={statistics.mean(futs):.2f} "
                  f"median_fwd={statistics.median(futs):.2f} "
                  f"avg_depth={statistics.mean(p['penetration_depth_pct'] for p in sub):.0f}%")

    out = Path("/var/www/FX_Proj/research/opportunity-audit/zone_penetration_broker_only.json")
    with open(out, 'w') as f:
        json.dump(all_pen, f, indent=2)
    print(f"\nSaved: {out}")


if __name__ == "__main__":
    main()
