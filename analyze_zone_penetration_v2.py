#!/usr/bin/env python3
"""
Analyze zone deep-penetration patterns (v2 - deduplicated).

Fixes vs v1:
- Auto-discovers all dates that have BOTH broker and footprint archives.
- Deduplicates zones: the rolling 20-bar lookback re-detects the same price
  area on nearly every bar; v2 merges overlapping zones and keeps the strongest.
- Minimum zone depth filter (absolute + ATR-relative).
- Penetration state machine: only the FIRST deep touch per zone visit counts;
  re-arms only after price closes back outside the zone (or cooldown expires).
"""

import json
import gzip
import os
import statistics
from pathlib import Path
from datetime import datetime

DATA_ROOT = Path("/var/www/FX_Proj/laravel-app/storage/app/private/research/clusterdelta/GC")
TF = '5m'

# Tunables
ZONE_LOOKBACK = 20
ZONE_WICK_MIN_RATIO = 0.20
ZONE_DEPARTURE_BARS = 5
ZONE_DEPARTURE_MIN = 0.5
MIN_ZONE_DEPTH = 0.5          # GC points - zones smaller than this are noise
DEPTH_ATR_MULT = 0.25         # zone depth must also be >= 25% of median bar range
PENETRATION_MIN_PCT = 0.30    # deep touch = >=30% into zone depth
REVERSAL_BARS = 5
REVERSAL_MIN_MULT = 0.5       # reversal must exceed 0.5x zone depth
ZONE_MERGE_TOLERANCE = 0.3    # price tolerance (GC points) when merging zones
ZONE_MERGE_BARS = 96          # merge zone detections within ~8h of each other
REARM_BARS = 24               # re-arm a zone after 24 bars even without exit


def load_gzipped_json(filepath):
    with gzip.open(filepath, 'rt') as f:
        return json.load(f)


def discover_dates():
    """Dates under TF that contain both broker/ and footprint/ archives."""
    dates = []
    for day_dir in sorted(DATA_ROOT.glob(f'{TF}/*/')):
        if (day_dir / 'broker').is_dir() and (day_dir / 'footprint').is_dir():
            dates.append(day_dir.name)
    return dates


def load_data_for_date(date_str):
    date_path = DATA_ROOT / TF / date_str
    broker_path = date_path / "broker"
    footprint_path = date_path / "footprint"

    broker_data = []
    for bf in sorted(os.listdir(broker_path)):
        if not bf.endswith('.json.gz'):
            continue
        try:
            broker_data.append(load_gzipped_json(broker_path / bf))
        except Exception as e:
            print(f"  Error loading broker {bf}: {e}")

    footprint_data = {}
    for ff in sorted(os.listdir(footprint_path)):
        if not ff.endswith('.json.gz'):
            continue
        try:
            data = load_gzipped_json(footprint_path / ff)
            footprint_data[data['bar']['time']] = data
        except Exception as e:
            print(f"  Error loading footprint {ff}: {e}")

    return broker_data, footprint_data


def bar_range(bar):
    return bar['high'] - bar['low']


def detect_zones_from_footprint(footprint_data, lookback=ZONE_LOOKBACK):
    """Raw zone candidates (pre-dedup), same logic as v1."""
    bars = sorted(footprint_data.values(), key=lambda x: x['bar']['time'])
    zones = []

    for i in range(lookback, len(bars) - ZONE_DEPARTURE_BARS):
        origin = bars[i]['bar']
        range_size = bar_range(origin)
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
            zone_type, zone_low, zone_high = 'DEMAND', origin['low'], body_bottom
        else:
            zone_type, zone_low, zone_high = 'SUPPLY', body_top, origin['high']

        confirmed, departure_strength = False, 0
        for j in range(1, ZONE_DEPARTURE_BARS + 1):
            if i + j >= len(bars):
                break
            nxt = bars[i + j]['bar']
            if zone_type == 'DEMAND' and nxt['close'] > zone_high:
                confirmed = True
                departure_strength = max(departure_strength,
                                          (nxt['close'] - zone_high) / range_size)
                break
            if zone_type == 'SUPPLY' and nxt['close'] < zone_low:
                confirmed = True
                departure_strength = max(departure_strength,
                                          (zone_low - nxt['close']) / range_size)
                break

        if confirmed and departure_strength > ZONE_DEPARTURE_MIN:
            zones.append({
                'type': zone_type,
                'low': zone_low,
                'high': zone_high,
                'origin_time': origin['time'],
                'depth': zone_high - zone_low,
                'wick_ratio': wick_ratio,
                'departure_strength': departure_strength,
                'range_size': range_size,
            })
    return zones


def dedup_zones(zones):
    """Merge zone detections of the same type whose price ranges overlap
    (within tolerance) and whose origins are close in time. Keep strongest."""
    zones = sorted(zones, key=lambda z: (z['type'], z['origin_time']))
    kept = []

    def overlaps(a, b):
        return (a['low'] <= b['high'] + ZONE_MERGE_TOLERANCE and
                a['high'] >= b['low'] - ZONE_MERGE_TOLERANCE)

    for z in zones:
        merged = False
        for k in kept:
            if (k['type'] == z['type'] and overlaps(k, z) and
                    abs(k['origin_time'] - z['origin_time']) <= ZONE_MERGE_BARS * 300):
                # keep the stronger detection, but widen the zone to cover both
                if z['departure_strength'] * z['depth'] > k['departure_strength'] * k['depth']:
                    z_low, z_high = min(k['low'], z['low']), max(k['high'], z['high'])
                    k.update(z)
                    k['low'], k['high'] = z_low, z_high
                    k['depth'] = z_high - z_low
                else:
                    k['low'] = min(k['low'], z['low'])
                    k['high'] = max(k['high'], z['high'])
                    k['depth'] = k['high'] - k['low']
                merged = True
                break
        if not merged:
            kept.append(dict(z))
    return kept


def filter_zones(zones, footprint_data):
    """Apply absolute + ATR-relative minimum depth filters."""
    ranges = [bar_range(v['bar']) for v in footprint_data.values()]
    med_range = statistics.median(ranges) if ranges else 0
    min_depth_atr = med_range * DEPTH_ATR_MULT if med_range else 0
    threshold = max(MIN_ZONE_DEPTH, min_depth_atr)

    kept = [z for z in zones if z['depth'] >= threshold]
    return kept, threshold, med_range


def analyze_zone_penetrations(broker_data, footprint_data, zones):
    """Penetration state machine: first deep touch per zone visit only."""
    broker_data = sorted(broker_data, key=lambda x: x['bar']['time'])
    tf_seconds = 300  # 5m

    # Index broker bars by timestamp for footprint lookups
    penetrations = []

    for zi, zone in enumerate(zones):
        zone_low, zone_high = zone['low'], zone['high']
        zone_depth = zone['high'] - zone['low']
        zone_type = zone['type']
        armed = True
        bars_since_touch = 0

        for i, broker in enumerate(broker_data):
            bar = broker['bar']
            timestamp = bar['time']
            if timestamp < zone['origin_time']:
                continue
            if timestamp not in footprint_data:
                continue
            fp_bar = footprint_data[timestamp]['bar']

            # Re-arm conditions: price closed back outside the zone, or cooldown
            if zone_type == 'DEMAND':
                exited = fp_bar['close'] > zone_high
            else:
                exited = fp_bar['close'] < zone_low
            bars_since_touch += 1
            if (not armed) and (exited or bars_since_touch >= REARM_BARS):
                armed = True
                bars_since_touch = 0

            # Does this bar penetrate the zone?
            penetrated, penetration_depth = False, 0
            if zone_type == 'DEMAND':
                if zone_low <= fp_bar['low'] < zone_high:
                    penetrated = True
                    penetration_depth = (zone_high - fp_bar['low']) / zone_depth
            else:
                if zone_low < fp_bar['high'] <= zone_high:
                    penetrated = True
                    penetration_depth = (fp_bar['high'] - zone_low) / zone_depth

            if not penetrated or penetration_depth < PENETRATION_MIN_PCT or not armed:
                continue

            # Measure forward move over next REVERSAL_BARS bars
            future_changes = []
            for j in range(1, REVERSAL_BARS + 2):
                if i + j >= len(broker_data):
                    break
                nxt = broker_data[i + j]['bar']
                if nxt['time'] in footprint_data:
                    nfp = footprint_data[nxt['time']]['bar']
                    if zone_type == 'DEMAND':
                        future_changes.append(nfp['close'] - fp_bar['close'])
                    else:
                        future_changes.append(fp_bar['close'] - nfp['close'])

            if len(future_changes) < REVERSAL_BARS:
                continae

            avg_future = statistics.mean(future_changes[:REVERSAL_BARS])
            max_future = max(future_changes[:REVERSAL_BARS])
            reversal = (avg_future > 0 and
                        max_future > zone_depth * REVERSAL_MIN_MULT)
            if not reversal:
                continue

            armed = False
            bars_since_touch = 0
            penetrations.append({
                'zone_id': zi,
                'zone_type': zone_type,
                'zone_low': zone_low,
                'zone_high': zone_high,
                'zone_depth': zone_depth,
                'penetration_time': datetime.fromtimestamp(timestamp).isoformat(),
                'penetration_timestamp': timestamp,
                'penetration_depth_pct': penetration_depth * 100,
                'penetration_price': fp_bar['close'],
                'avg_future_change': avg_future,
                'max_future_change': max_future,
                'delta': fp_bar.get('delta', 0),
                'volume': fp_bar.get('ask', 0) + fp_bar.get('bid', 0),
                'future_bars': len(future_changes),
            })

    return penetrations


def main():
    dates = discover_dates()
    print(f"Dates with broker+footprint archives ({TF}): {dates}")
    print("=" * 80)

    all_penetrations = {'demand': [], 'supply': [], 'daily_summary': {}}

    for date in dates:
        print(f"\nAnalyzing {date} ({TF})...")
        broker_data, footprint_data = load_data_for_date(date)
        if not broker_data or not footprint_data:
            print("  Insufficient data, skipping")
            continue

        raw_zones = detect_zones_from_footprint(footprint_data)
        zones = dedup_zones(raw_zones)
        zones, depth_threshold, med_range = filter_zones(zones, footprint_data)
        print(f"  Raw zones: {len(raw_zones)} -> deduped: {len(dedup_zones(raw_zones))} "
              f"-> after depth filter (>={depth_threshold:.2f}, med range {med_range:.2f}): {len(zones)}")

        penetrations = analyze_zone_penetrations(broker_data, footprint_data, zones)
        demand_pen = [p for p in penetrations if p['zone_type'] == 'DEMAND']
        supply_pen = [p for p in penetrations if p['zone_type'] == 'SUPPLY']

        print(f"  Deep penetrations (deduped): {len(penetrations)} "
              f"(demand={len(demand_pen)}, supply={len(supply_pen)})")

        all_penetrations['demand'].extend(demand_pen)
        all_penetrations['supply'].extend(supply_pen)
        all_penetrations['daily_summary'][date] = {
            'raw_zones': len(raw_zones),
            'zones_detected': len(zones),
            'depth_threshold': round(depth_threshold, 3),
            'median_bar_range': round(med_range, 3),
            'total_penetrations': len(penetrations),
            'demand_penetrations': len(demand_pen),
            'supply_penetrations': len(supply_pen),
        }

    print("\n" + "=" * 80)
    print("OVERALL SUMMARY")
    print("=" * 80)

    total_demand = len(all_penetrations['demand'])
    total_supply = len(all_penetrations['supply'])
    total = total_demand + total_supply
    print(f"\nTotal demand penetrations: {total_demand}")
    print(f"Total supply penetrations: {total_supply}")
    print(f"Total: {total}")

    for key, label in (('demand', 'DEMAND'), ('supply', 'SUPPLY')):
        arr = all_penetrations[key]
        if not arr:
            continue
        print(f"\n{'-' * 80}\n{label} ZONE PENETRATION PATTERNS\n{'-' * 80}")
        print(f"  Avg penetration depth: {statistics.mean(p['penetration_depth_pct'] for p in arr):.2f}%")
        print(f"  Avg future change (5 bars): {statistics.mean(p['avg_future_change'] for p in arr):.2f}")
        print(f"  Avg delta: {statistics.mean(p['delta'] for p in arr):.2f}")
        print(f"  Avg volume: {statistics.mean(p['volume'] for p in arr):.0f}")
        print(f"  Unique zones touched: {len(set(p['zone_id'] for p in arr))}")

    output_path = Path("/var/www/FX_Proj/research/opportunity-audit/zone_penetration_analysis_v2.json")
    output_path.parent.mkdir(parents=True, exist_ok=True)
    with open(output_path, 'w') as f:
        json.dump(all_penetrations, f, indent=2)
    print(f"\nDetailed results saved to: {output_path}")


if __name__ == "__main__":
    main()
