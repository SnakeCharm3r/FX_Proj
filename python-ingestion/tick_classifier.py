"""
tick_classifier.py
──────────────────
Estimates tick direction from midpoint changes; this is not aggressor-side data.

Tick Rule:
  price > prev_price  →  estimated BUY tick
  price < prev_price  →  estimated SELL tick
  price == prev_price →  carry forward previous direction
"""


class TickClassifier:
    def __init__(self):
        self._prev_price: float | None = None
        self._prev_direction: str = "UNKNOWN"

    def classify(self, bid: float, ask: float) -> dict:
        """
        Return quote fields and a midpoint tick-rule estimate.

        mid  = (bid + ask) / 2  — used for direction comparison
        side = 'BUY' | 'SELL'
        """
        mid = (bid + ask) / 2.0

        if self._prev_price is None:
            direction = "UNKNOWN"
        elif mid > self._prev_price:
            direction = "BUY"
        elif mid < self._prev_price:
            direction = "SELL"
        else:
            direction = self._prev_direction  # carry forward (Lee-Ready rule)

        self._prev_price = mid
        if direction in ("BUY", "SELL"):
            self._prev_direction = direction

        return {
            "bid":       round(bid, 5),
            "ask":       round(ask, 5),
            "mid":       round(mid, 5),
            "spread":    round((ask - bid) * 10, 1),   # spread in pips (gold: *10)
            "direction": direction,
        }

    def reset(self):
        self._prev_price = None
        self._prev_direction = "UNKNOWN"
