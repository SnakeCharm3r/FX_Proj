"""Build a broker quote-tick footprint, explicitly distinct from trade volume."""

import time


TF_SECONDS = {"1m": 60, "5m": 300, "15m": 900, "30m": 1800, "1h": 3600, "4h": 14400}


class TickFootprintBuilder:
    """Aggregate cTrader quote changes by price and estimate delta with the tick rule."""

    def __init__(self, publisher, timeframes: list[str], tick_size: float):
        self._publisher = publisher
        self._timeframes = [tf for tf in timeframes if tf in TF_SECONDS]
        self._tick_size = max(float(tick_size), 0.00000001)
        self._bars = {tf: None for tf in self._timeframes}
        self._updates = 0

    def _price(self, value: float) -> float:
        return round(round(float(value) / self._tick_size) * self._tick_size, 8)

    def _new_bar(self, tf: str, open_time: int, mid: float, tick: dict) -> dict:
        return {
            "source": "pepperstone_ctrader",
            "instrument": "XAUUSD",
            "timeframe": tf,
            "time": open_time,
            "updated_at": int(tick.get("ts", time.time())),
            "closed": False,
            "tick_size": self._tick_size,
            "open": mid,
            "high": mid,
            "low": mid,
            "close": mid,
            "bid": tick["bid"],
            "ask": tick["ask"],
            "spread": tick["ask"] - tick["bid"],
            "bid_quote_updates": 0,
            "ask_quote_updates": 0,
            "buy_ticks": 0,
            "sell_ticks": 0,
            "delta_ticks": 0,
            "delta_method": "midprice_tick_rule_estimate",
            "volume_semantics": "quote_update_count_not_traded_volume",
            "levels": {},
        }

    def process(self, tick: dict) -> None:
        if not tick.get("bid") or not tick.get("ask"):
            return
        ts = int(tick.get("ts", time.time()))
        mid = self._price((float(tick["bid"]) + float(tick["ask"])) / 2)
        rolled = False
        self._updates += 1

        for tf in self._timeframes:
            open_time = (ts // TF_SECONDS[tf]) * TF_SECONDS[tf]
            bar = self._bars[tf]
            if bar is None:
                bar = self._new_bar(tf, open_time, mid, tick)
                self._bars[tf] = bar
            elif open_time > bar["time"]:
                self._publish(tf, bar, closed=True)
                bar = self._new_bar(tf, open_time, mid, tick)
                self._bars[tf] = bar
                rolled = True

            bar["updated_at"] = ts
            bar["high"] = max(bar["high"], mid)
            bar["low"] = min(bar["low"], mid)
            bar["close"] = mid
            bar["bid"] = float(tick["bid"])
            bar["ask"] = float(tick["ask"])
            bar["spread"] = float(tick["ask"]) - float(tick["bid"])

            if tick.get("bid_updated"):
                bar["bid_quote_updates"] += 1
                self._level(bar, self._price(tick["bid"]))["bid_quote_updates"] += 1
            if tick.get("ask_updated"):
                bar["ask_quote_updates"] += 1
                self._level(bar, self._price(tick["ask"]))["ask_quote_updates"] += 1

            direction = tick.get("direction")
            if direction in ("BUY", "SELL"):
                level = self._level(bar, mid)
                if direction == "BUY":
                    bar["buy_ticks"] += 1
                    level["buy_ticks"] += 1
                else:
                    bar["sell_ticks"] += 1
                    level["sell_ticks"] += 1
                bar["delta_ticks"] = bar["buy_ticks"] - bar["sell_ticks"]

        # Keep write rate modest while still exposing the first tick of each new bar.
        if rolled or self._updates % 10 == 0:
            self.publish_live()

    @staticmethod
    def _level(bar: dict, price: float) -> dict:
        key = f"{price:.8f}"
        if key not in bar["levels"]:
            bar["levels"][key] = {
                "price": price,
                "bid_quote_updates": 0,
                "ask_quote_updates": 0,
                "buy_ticks": 0,
                "sell_ticks": 0,
            }
        return bar["levels"][key]

    def _snapshot(self, bar: dict, closed: bool = False) -> dict:
        snapshot = {key: value for key, value in bar.items() if key != "levels"}
        snapshot["closed"] = closed
        snapshot["quote_updates"] = bar["bid_quote_updates"] + bar["ask_quote_updates"]
        snapshot["levels"] = sorted(bar["levels"].values(), key=lambda level: level["price"])
        snapshot["poc_quote_activity"] = max(
            snapshot["levels"],
            key=lambda level: level["bid_quote_updates"] + level["ask_quote_updates"],
            default={"price": None},
        )["price"]
        return snapshot

    def _publish(self, tf: str, bar: dict, closed: bool = False) -> None:
        self._publisher.publish_ctrader_footprint(self._snapshot(bar, closed), closed=closed)

    def publish_live(self) -> None:
        for tf, bar in self._bars.items():
            if bar:
                self._publish(tf, bar)

    def flush(self) -> None:
        for tf, bar in self._bars.items():
            if bar:
                self._publish(tf, bar, closed=True)
                self._bars[tf] = None
