"""
redis_publisher.py
──────────────────
Pushes tick data and completed bars to Redis.
Laravel reads these keys directly via OrderflowMetricsService.

Redis key layout:
  xauusd:tick:latest          → JSON string of latest tick
  xauusd:bars:{tf}            → Redis list, LPUSH (newest first), trimmed to 500
  xauusd:bars:live:{tf}       → JSON string of current open (incomplete) bar
"""

import json
import logging
import os
import redis
from collections import defaultdict
from datetime import datetime, timezone
from zoneinfo import ZoneInfo

logger = logging.getLogger(__name__)


class RedisPublisher:
    def __init__(self):
        self._client = redis.Redis(
            host=os.getenv("REDIS_HOST", "127.0.0.1"),
            port=int(os.getenv("REDIS_PORT", 6379)),
            password=os.getenv("REDIS_PASSWORD") or None,
            decode_responses=True,
            socket_connect_timeout=5,
            socket_timeout=5,
            retry_on_timeout=True,
        )
        self._bar_list_max = 2200

    def ping(self) -> bool:
        try:
            return self._client.ping()
        except redis.RedisError as e:
            logger.error(f"Redis ping failed: {e}")
            return False

    def publish_tick(self, tick: dict):
        """Store latest tick — overwritten every tick."""
        try:
            key = "ctrader:xauusd:tick:latest" if tick.get("source") == "pepperstone_ctrader" else "xauusd:tick:latest"
            self._client.set(key, json.dumps({
                "bid":       tick["bid"],
                "ask":       tick["ask"],
                "mid":       tick["mid"],
                "spread":    tick["spread"],
                "direction": tick["direction"],
                "ts":        int(__import__("time").time()),
                "source": tick.get("source", "ctrader"),
                "delta_method": tick.get("delta_method"),
            }))
        except redis.RedisError as e:
            logger.warning(f"Redis tick publish failed: {e}")

    def publish_ctrader_connection(self, state: str, backfill_state: str | None = None,
                                   last_message_at: int | None = None):
        """Expose API connection health separately from the age of the last quote."""
        key = "ctrader:xauusd:connection:status"
        try:
            current = json.loads(self._client.get(key) or "{}")
            current.update({"state": state, "updated_at": int(__import__("time").time())})
            if backfill_state is not None:
                current["backfill_state"] = backfill_state
            if last_message_at is not None:
                current["last_message_at"] = int(last_message_at)
            self._client.set(key, json.dumps(current), ex=86400)
        except (redis.RedisError, ValueError, TypeError) as e:
            logger.warning(f"cTrader connection status publish failed: {e}")

    def publish_closed_bar(self, bar: dict):
        """
        Push a completed bar onto the front of the list for its timeframe.
        Laravel reads: Redis::lrange("xauusd:bars:{tf}", 0, 199)
        """
        tf  = bar["tf"]
        prefix = "ctrader:xauusd:bars" if bar.get("source") == "pepperstone_ctrader" else "xauusd:bars"
        key = f"{prefix}:{tf}"
        try:
            pipe = self._client.pipeline()
            pipe.lpush(key, json.dumps(bar))
            max_bars = self._bar_list_max if bar.get("source") == "pepperstone_ctrader" else 500
            pipe.ltrim(key, 0, max_bars - 1)
            pipe.execute()
            logger.debug(f"Bar published: {tf} O={bar['open']} C={bar['close']} Δ={bar['delta']}")
        except redis.RedisError as e:
            logger.warning(f"Redis bar publish failed [{tf}]: {e}")

    def publish_live_bar(self, tf: str, bar: dict):
        """Overwrite the current open bar snapshot (for real-time dashboard)."""
        try:
            prefix = "ctrader:xauusd:bars:live" if bar.get("source") == "pepperstone_ctrader" else "xauusd:bars:live"
            self._client.set(f"{prefix}:{tf}", json.dumps(bar))
        except redis.RedisError as e:
            logger.warning(f"Redis live bar publish failed [{tf}]: {e}")

    def publish_replay_bars(self, bars: list[dict], start_ts: int, end_ts: int) -> bool:
        """Merge historical cTrader bars into day-partitioned chart replay keys."""
        grouped = defaultdict(dict)
        for bar in bars:
            if not isinstance(bar, dict) or not isinstance(bar.get("time"), int):
                continue
            day = datetime.fromtimestamp(bar["time"], timezone.utc).astimezone(
                ZoneInfo("Africa/Dar_es_Salaam")
            ).strftime("%Y-%m-%d")
            grouped[(day, bar["tf"])][bar["time"]] = dict(bar)

        try:
            pipe = self._client.pipeline()
            for (day, tf), incoming in grouped.items():
                key = f"ctrader:xauusd:replay:{day}:{tf}"
                merged = {}
                for raw in self._client.lrange(key, 0, 2199):
                    try:
                        existing = json.loads(raw)
                        merged[int(existing["time"])] = existing
                    except (ValueError, KeyError, TypeError):
                        continue
                merged.update(incoming)
                for bar in merged.values():
                    bar["data_origin"] = "historical_bid_ask_replay"
                    bar["closed"] = True
                pipe.delete(key)
                encoded = [json.dumps(merged[stamp]) for stamp in sorted(merged)]
                if encoded:
                    pipe.rpush(key, *encoded)
                    pipe.expire(key, 9 * 86400)

            pipe.set("ctrader:xauusd:replay:coverage", json.dumps({
                "start": int(start_ts), "end": int(end_ts), "completed_at": int(__import__("time").time())
            }))
            pipe.execute()
            return True
        except redis.RedisError as e:
            logger.warning(f"cTrader replay publish failed: {e}")
            return False

    def mark_ctrader_opportunities_pending(self, start_ts: int, end_ts: int) -> bool:
        try:
            self._client.set("ctrader:xauusd:opportunities:pending", json.dumps({
                "start": int(start_ts), "end": int(end_ts)
            }))
            return True
        except redis.RedisError as e:
            logger.warning(f"cTrader opportunity catch-up marker failed: {e}")
            return False

    def publish_ctrader_footprint(self, snapshot: dict, closed: bool = False):
        """Store cTrader quote-tick footprints separately from ClusterDelta data."""
        tf = snapshot["timeframe"]
        prefix = f"ctrader:xauusd:footprint:{tf}"
        payload = json.dumps(snapshot)
        try:
            self._client.setex(f"{prefix}:latest", 604800, payload)
            if closed:
                history = f"{prefix}:history"
                pipe = self._client.pipeline()
                pipe.lpush(history, payload)
                pipe.ltrim(history, 0, 99)
                pipe.expire(history, 604800)
                pipe.execute()
        except redis.RedisError as e:
            logger.warning(f"cTrader footprint publish failed [{tf}]: {e}")

    def get_bar_count(self, tf: str) -> int:
        try:
            return self._client.llen(f"xauusd:bars:{tf}")
        except redis.RedisError:
            return 0

    def flush_bars(self, tf: str):
        """Clear all bars for a timeframe (used on restart/reconnect)."""
        try:
            self._client.delete(f"xauusd:bars:{tf}")
        except redis.RedisError:
            pass
