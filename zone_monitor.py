#!/usr/bin/env python3
"""
Live 1H zone monitor driven by MT5/broker candles (Redis), with optional
ClusterDelta footprint confluence (delta, bid/ask, imbalances).

Works with ClusterDelta feed DOWN: zones, penetrations, breaks and
invalidations are computed from broker OHLC alone. When footprint data is
available (Redis history keys, falling back to the on-disk archive), each
event is enriched with delta/imbalance confluence.

Usage:
  python3 zone_monitor.py --once                 # snapshot: zones + last events
  python3 zone_monitor.py --loop 60              # poll every 60s
  python3 zone_monitor.py --replay 2026-10-01    # replay archive from date
"""

import json
import gzip
import os
import socket
import sys
import time
import argparse
import statistics
from pathlib import Path
from datetime import datetime, timezone

REDIS_HOST, REDIS_PORT = '127.0.0.1', 6379
INSTRUMENT = 'GC'
BROKER_TF = '1h'
FP_TFS = ['1h', '15m', '5m']          # footprint confluence timeframes to try
ARCHIVE_ROOT = Path('/var/www/FX_Proj/laravel-app/storage/app/private/research/clusterdelta')
EVENTS_PATH = Path('/var/www/FX_Proj/research/zone-events.jsonl')
STATE_PATH = Path('/var/www/FX_Proj/research/zone_monitor_state.json')

# Zone parameters (mirrors analyze_zone_penetration_1h_continuous.py)
WICK_MIN_RATIO = 0.20
DEPARTURE_BARS = 5
DEPARTURE_MIN = 0.5
MIN_ZONE_DEPTH = 0.5
DEPTH_ATR_MULT = 0.25
PENETRATION_MIN_PCT = 0.30
REVERSAL_BARS = 5
ZONE_MERGE_TOLERANCE = 0.3
ZONE_MERGE_SECONDS = 24 * 3600
ZONE_MAX_AGE_SECONDS = 30 * 86400
REARM_SECONDS = 24 * 3600


# ---------------------------------------------------------------- Redis ----
class MiniRedis:
    """Tiny RESP client - avoids the redis-py dependency."""
    def __init__(self, host=REDIS_HOST, port=REDIS_PORT):
        self.sock = socket.create_connection((host, port), timeout=5)
        self.buf = b''

    def _line(self):
        while b'\r\n' not in self.buf:
            chunk = self.sock.recv(65536)
            if not chunk:
                raise ConnectionError('redis closed')
            self.buf += chunk
        line, self.buf = self.buf.split(b'\r\n', 1)
        return line

    def _read(self, n):
        while len(self.buf) < n + 2:
            chunk = self.sock.recv(65536)
            if not chunk:
                raise ConnectionError('redis closed')
            self.buf += chunk
        out, self.buf = self.buf[:n], self.buf[n + 2:]
        return out

    def _reply(self):
        line = self._line()
        t, rest = line[:1], line[1:]
        if t == b'+':
            return rest.decode()
        if t == b'-':
            raise RuntimeError(rest.decode())
        if t == b':':
            return int(rest)
        if t == b'$':
            n = int(rest)
            return None if n == -1 else self._read(n).decode()
        if t == b'*':
            n = int(rest)
            return [self._reply() for _ in range(n)] if n >= 0 else None
        raise RuntimeError(f'bad reply {line!r}')

    def cmd(self, *args):
        out = f'*{len(args)}\r\n'.encode()
        for a in args:
            a = str(a).encode()
            out += f'${len(a)}\r\n'.encode() + a + b'\r\n'
        self.sock.sendall(out)
        return self._reply()


# ------------------------------------------------------------- data load ---
def redis_bars(r, tf, limit=500):
    """Return broker bars newest-first decoded, as list of dicts (oldest->newest)."""
    key = f'clusterdelta:{INSTRUMENT}:{tf}'
    times = r.cmd('ZREVRANGE', f'{key}:times', 0, limit - 1)
    if not times:
        return []
    vals = r.cmd('HMGET', f'{key}:values', *times)
    bars = []
    for raw in vals:
        if not raw:
            continue
        try:
            b = json.loads(raw)
        except Exception:
            continue
        if all(k in b for k in ('open', 'high', 'low', 'close', 'time')):
            bars.append(b)
    bars.reverse()  # chronological
    return bars


def archive_bars(tf, start_ts=None, limit=None):
    """Load broker bars from the gzipped archive for replay/backfill."""
    bars = {}
    root = ARCHIVE_ROOT / INSTRUMENT / tf
    if not root.is_dir():
        return []
    for day in sorted(root.iterdir()):
        bdir = day / 'broker'
        if not bdir.is_dir():
            continue
        for f in sorted(os.listdir(bdir)):
            if not f.endswith('.json.gz'):
                continue
            try:
                bar = json.load(gzip.open(bdir / f, 'rt'))['bar']
                if start_ts is None or bar['time'] >= start_ts:
                    bars[bar['time']] = bar
            except Exception:
                pass
    out = [bars[t] for t in sorted(bars)]
    return out[-limit:] if limit else out


# --------------------------------------------------------- footprint conf ---
def footprint_for_timestamp(ts):
    """Find a footprint bar matching ts: Redis history first, then archive."""
    # 1) live Redis footprint history
    try:
        r = getattr(footprint_for_timestamp, '_r', None)
        if r is None:
            r = footprint_for_timestamp._r = MiniRedis()
        for tf in FP_TFS:
            key = f'clusterdelta:footprint:{INSTRUMENT}:{tf}:history'
            vals = r.cmd('HMGET', f'{key}:values', ts)
            if vals and vals[0]:
                b = json.loads(vals[0])
                if isinstance(b, dict) and 'bar' in b:
                    return enrich_footprint(b['bar'])
                return enrich_footprint(b)
    except Exception:
        pass
    # 2) on-disk archive: bar time -> date dir per tf
    day = datetime.fromtimestamp(ts).strftime('%Y-%m-%d')
    for tf in FP_TFS:
        fdir = ARCHIVE_ROOT / INSTRUMENT / tf / day / 'footprint'
        if not fdir.is_dir():
            continue
        for f in os.listdir(fdir):
            if not f.endswith('.json.gz') or not f.startswith(str(ts)):
                continue
            try:
                return enrich_footprint(json.load(gzip.open(fdir / f, 'rt'))['bar'])
            except Exception:
                pass
    return None


def enrich_footprint(bar):
    """Reduce a footprint bar to confluence metrics."""
    ask = float(bar.get('ask', 0) or 0)
    bid = float(bar.get('bid', 0) or 0)
    volume = float(bar.get('volume', 0) or (ask + bid))
    delta = float(bar.get('delta', ask - bid) or 0)
    levels = bar.get('levels') or []
    imbalances = 0
    for lv in levels:
        if lv.get('ask_imbalance') or lv.get('bid_imbalance'):
            imbalances += 1
    return {
        'available': True,
        'tf_bar_time': bar.get('time'),
        'delta': delta,
        'delta_pct': round(100 * delta / volume, 2) if volume else 0,
        'volume': volume,
        'bid_ask_ratio': round(ask / bid, 3) if bid else None,
        'imbalances': imbalances,
        'poc': bar.get('poc'),
    }


# ------------------------------------------------------------- zone engine --
class Zone:
    _next_id = 1

    def __init__(self, ztype, low, high, origin_time, depth, wick_ratio, strength):
        self.id = Zone._next_id; Zone._next_id += 1
        self.type = ztype
        self.low, self.high = low, high
        self.depth = high - low
        self.origin_time = origin_time
        self.wick_ratio = wick_ratio
        self.strength = strength
        self.status = 'armed'          # armed | inside | broken | expired
        self.last_inside_time = None
        self.penetrations = 0

    def contains(self, price):
        return self.low <= price <= self.high

    def broke(self, close):
        return close < self.low if self.type == 'DEMAND' else close > self.high

    def exited(self, close):
        return close > self.high if self.type == 'DEMAND' else close < self.low

    def to_dict(self):
        return {'id': self.id, 'type': self.type, 'low': round(self.low, 2),
                'high': round(self.high, 2), 'depth': round(self.depth, 2),
                'origin_time': self.origin_time, 'status': self.status,
                'penetrations': self.penetrations}


class ZoneEngine:
    """Online zone lifecycle: form -> confirm -> penetrate -> break/reverse."""

    def __init__(self, emit):
        self.zones = []
        self.pending = []      # candidate wick bars awaiting departure
        self.bars_seen = []    # recent closes for median range
        self.emit = emit
        self.zone_seq = []     # bars since zone origin for merge window

    # -- detection ---------------------------------------------------------
    def _median_range(self):
        r = [b['high'] - b['low'] for b in self.bars_seen[-50:] if b['high'] > b['low']]
        return statistics.median(r) if r else 0

    def _maybe_confirm_pending(self, idx, bar):
        still = []
        for cand in self.pending:
            i = cand['idx']
            rng = cand['range']
            if idx - i > DEPARTURE_BARS:
                continue  # expired unconfirmed
            if cand['type'] == 'DEMAND' and bar['close'] > cand['high']:
                self._add_zone(cand, (bar['close'] - cand['high']) / rng)
            elif cand['type'] == 'SUPPLY' and bar['close'] < cand['low']:
                self._add_zone(cand, (cand['low'] - bar['close']) / rng)
            else:
                still.append(cand)
        self.pending = still

    def _add_zone(self, cand, strength):
        if strength <= DEPARTURE_MIN:
            return
        depth = cand['high'] - cand['low']
        thr = max(MIN_ZONE_DEPTH, self._median_range() * DEPTH_ATR_MULT)
        if depth < thr:
            return
        # merge with existing active zone of same type overlapping in price
        for z in self.zones:
            if (z.type == cand['type'] and z.status in ('armed', 'inside') and
                    z.low <= cand['high'] + ZONE_MERGE_TOLERANCE and
                    z.high >= cand['low'] - ZONE_MERGE_TOLERANCE and
                    abs(z.origin_time - cand['time']) <= ZONE_MERGE_SECONDS):
                z.low = min(z.low, cand['low']); z.high = max(z.high, cand['high'])
                z.depth = z.high - z.low
                return
        z = Zone(cand['type'], cand['low'], cand['high'], cand['time'],
                 depth, cand['wick_ratio'], strength)
        self.zones.append(z)
        self.emit({'event': 'ZONE_FORMED', 'zone': z.to_dict(),
                   'bar_time': cand['time'],
                   'bar': self._bar_brief(self.bars_seen_map[cand['time']])})

    # -- per-bar update ----------------------------------------------------
    def on_bar(self, bar, bars_seen_map):
        self.bars_seen_map = bars_seen_map
        self.bars_seen.append(bar)
        idx = len(self.bars_seen) - 1
        now = bar['time']

        # 1) confirm pending wick candidates
        self._maybe_confirm_pending(idx, bar)

        # 2) current bar itself may be a wick candidate
        rng = bar['high'] - bar['low']
        if rng > 0:
            bt, bb = max(bar['open'], bar['close']), min(bar['open'], bar['close'])
            wt, wb = bar['high'] - bt, bb - bar['low']
            wr = max(wt, wb) / rng
            if wr >= WICK_MIN_RATIO:
                if wb > wt:
                    self.pending.append({'idx': idx, 'time': now, 'type': 'DEMAND',
                                         'low': bar['low'], 'high': bb,
                                         'range': rng, 'wick_ratio': wr})
                else:
                    self.pending.append({'idx': idx, 'time': now, 'type': 'SUPPLY',
                                         'low': bt, 'high': bar['high'],
                                         'range': rng, 'wick_ratio': wr})

        # 3) update zones: expiry, break, penetration, re-arm
        for z in self.zones:
            if z.status in ('broken', 'expired'):
                continue
            if now - z.origin_time > ZONE_MAX_AGE_SECONDS:
                z.status = 'expired'
                self.emit({'event': 'ZONE_EXPIRED', 'zone': z.to_dict(), 'bar_time': now})
                continue

            close = bar['close']

            # BREAK: close through the far side -> zone invalidated
            if z.broke(close):
                z.status = 'broken'
                self.emit({'event': 'ZONE_BROKEN', 'zone': z.to_dict(),
                           'bar_time': now, 'close': close,
                           'confluence': self._confluence(now)})
                continue

            # penetration check (price trades into zone >=30% depth)
            penetrated, pdepth = False, 0
            if z.type == 'DEMAND' and z.low <= bar['low'] < z.high:
                penetrated, pdepth = True, (z.high - bar['low']) / z.depth
            elif z.type == 'SUPPLY' and z.low < bar['high'] <= z.high:
                penetrated, pdepth = True, (bar['high'] - z.low) / z.depth

            if penetrated and pdepth >= PENETRATION_MIN_PCT:
                if z.status == 'armed':
                    z.status = 'inside'
                    z.penetrations += 1
                    z.last_inside_time = now
                    self.emit({'event': 'PENETRATION', 'zone': z.to_dict(),
                               'bar_time': now, 'depth_pct': round(pdepth * 100, 1),
                               'price': close, 'confluence': self._confluence(now)})
                elif z.status == 'inside' and now - (z.last_inside_time or now) > REARM_SECONDS:
                    z.status = 'armed'   # re-arm after cooldown inside zone
            elif z.status == 'inside':
                z.status = 'armed'       # price left zone -> re-arm

            # REVERSAL: after penetration, close back out the origin side
            if z.status == 'inside' and z.exited(close):
                z.status = 'armed'
                self.emit({'event': 'REVERSAL_EXIT', 'zone': z.to_dict(),
                           'bar_time': now, 'close': close,
                           'confluence': self._confluence(now)})

        # 4) prune dead zones occasionally
        if len(self.zones) > 200:
            self.zones = [z for z in self.zones
                          if z.status not in ('broken', 'expired') or
                          now - z.origin_time < 7 * 86400]

    def _confluence(self, ts):
        fp = footprint_for_timestamp(ts)
        return fp if fp else {'available': False}

    @staticmethod
    def _bar_brief(bar):
        return {'o': bar['open'], 'h': bar['high'], 'l': bar['low'],
                'c': bar['close'], 't': bar['time']}

    def active_zones(self):
        return [z.to_dict() for z in self.zones if z.status in ('armed', 'inside')]


# ------------------------------------------------------------------ emit ---
def emit_factory(path=EVENTS_PATH, verbose=True):
    path.parent.mkdir(parents=True, exist_ok=True)
    fh = open(path, 'a')

    def emit(ev):
        ev['emitted_at'] = datetime.now(timezone.utc).isoformat()
        fh.write(json.dumps(ev) + '\n')
        fh.flush()
        if verbose:
            z = ev.get('zone', {})
            print(f"[{ev['emitted_at']}] {ev['event']}: {z.get('type','')} "
                  f"[{z.get('low','')}-{z.get('high','')}] "
                  f"bar={datetime.fromtimestamp(ev.get('bar_time',0)):%Y-%m-%d %H:%M} "
                  f"conf={ev.get('confluence',{}).get('available','-')}")
    return emit


def feed_bars(engine, bars, emit):
    """Feed bars to engine, dedup by timestamp, skip already-seen."""
    seen = getattr(feed_bars, '_seen', set())
    bars_map = {b['time']: b for b in bars}
    new = [b for b in bars if b['time'] not in seen]
    for b in new:
        engine.on_bar(b, bars_map)
        seen.add(b['time'])
    feed_bars._seen = seen
    return len(new)


# -------------------------------------------------------------------- main --
def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--once', action='store_true', help='single snapshot')
    ap.add_argument('--loop', type=int, default=0, metavar='SEC',
                    help='poll interval seconds')
    ap.add_argument('--replay', metavar='YYYY-MM-DD',
                    help='replay archive starting at date (one-shot)')
    ap.add_argument('--tf', default=BROKER_TF)
    args = ap.parse_args()

    emit = emit_factory()
    engine = ZoneEngine(emit)

    if args.replay:
        start = int(datetime.fromisoformat(args.replay).timestamp())
        bars = archive_bars(args.tf, start_ts=start)
        print(f"Replaying {len(bars)} archived {args.tf} bars from {args.replay}")
        feed_bars(engine, bars, emit)
        print(f"Active zones: {len(engine.active_zones())}")
        return

    r = MiniRedis()
    if args.once:
        bars = redis_bars(r, args.tf, 500)
        print(f"Loaded {len(bars)} {args.tf} bars from Redis "
              f"({datetime.fromtimestamp(bars[0]['time']):%Y-%m-%d %H:%M} .. "
              f"{datetime.fromtimestamp(bars[-1]['time']):%Y-%m-%d %H:%M})" if bars else 'no bars')
        feed_bars(engine, bars, emit)
        print(f"\nActive zones ({len(engine.active_zones())}):")
        for z in engine.active_zones():
            print(f"  {z['type']:6} [{z['low']:>9}-{z['high']:>9}] depth={z['depth']:.2f} "
                  f"status={z['status']} pens={z['penetrations']} "
                  f"origin={datetime.fromtimestamp(z['origin_time']):%m-%d %H:%M}")
        return

    # loop mode: seed from Redis then poll
    bars = redis_bars(r, args.tf, 500)
    feed_bars(engine, bars, emit)
    print(f"Zone monitor live. Polling {args.tf} bars every {args.loop}s. Ctrl-C to stop.")
    while True:
        try:
            r = MiniRedis()
            bars = redis_bars(r, args.tf, 50)
            n = feed_bars(engine, bars, emit)
            if n:
                print(f"  ... {n} new bar(s), {len(engine.active_zones())} active zones")
        except Exception as e:
            print(f"  redis error: {e} - retrying")
        time.sleep(args.loop)


if __name__ == '__main__':
    main()
