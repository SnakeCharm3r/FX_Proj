"""
ctrader_connector.py
────────────────────
Connects to Pepperstone via cTrader Open API (Spotware).
Streams live XAUUSD ticks and feeds them to TickClassifier → BarBuilder → RedisPublisher.

Protocol:  Google Protobuf over TCP (TLS)
Library:   ctrader-open-api  (pip install ctrader-open-api)
Auth flow: OAuth app authentication followed by account authentication with an access token
"""

import logging
import os
import time
import time

from twisted.internet import reactor
from twisted.internet.task import LoopingCall
from ctrader_open_api import Client, Protobuf, TcpProtocol, EndPoints
from ctrader_open_api.messages.OpenApiMessages_pb2 import (
    ProtoOAApplicationAuthReq,
    ProtoOAAccountAuthReq,
    ProtoOAGetAccountListByAccessTokenReq,
    ProtoOAErrorRes,
    ProtoOASubscribeSpotsReq,
    ProtoOASymbolsListReq,
    ProtoOAGetTickDataReq,
)
from ctrader_open_api.messages.OpenApiModelMessages_pb2 import ProtoOAQuoteType

from tick_classifier  import TickClassifier
from bar_builder      import BarBuilder
from redis_publisher  import RedisPublisher
from tick_footprint import TickFootprintBuilder

logger = logging.getLogger(__name__)


class CTraderConnector:
    def __init__(
        self,
        classifier:  TickClassifier,
        bar_builder: BarBuilder,
        publisher:   RedisPublisher,
    ):
        self._classifier  = classifier
        self._bar_builder = bar_builder
        self._publisher   = publisher

        self._client_id     = os.getenv("CLIENT_ID",     "")
        self._client_secret = os.getenv("CLIENT_SECRET", "")
        self._access_token  = os.getenv("ACCESS_TOKEN",  "")
        self._account_id    = int(os.getenv("ACCOUNT_ID", "0"))
        self._demo          = os.getenv("DEMO", "true").lower() == "true"
        self._symbol_name   = os.getenv("SYMBOL", "XAUUSD")

        self._symbol_id: int = 0
        self._latest_bid: float | None = None
        self._latest_ask: float | None = None
        self._footprint: TickFootprintBuilder | None = None
        self._client:    Client = None
        self._connected: bool   = False
        self._authenticated = False
        self._tick_count: int   = 0
        self._history_windows: list[tuple[int, int]] = []
        self._history_series: dict[str, list[tuple[int, float]]] = {"BID": [], "ASK": []}
        self._history_active_request: tuple[int, int, str] | None = None
        self._history_bars: list[dict] = []
        self._history_builder = None
        self._history_classifier = None
        self._history_prior_bid: float | None = None
        self._history_prior_ask: float | None = None
        self._history_active = False
        self._last_spot_at = 0.0
        self._last_message_at = 0.0
        self._backfill_state = "idle"
        self._recycling_client = False

    # ── Public entry point ────────────────────────────────────────────────────

    def start(self):
        """Start the Twisted reactor loop (blocking)."""
        self._connect()
        self._connection_watch = LoopingCall(self._check_spot_connection)
        self._connection_watch.start(15, now=False)
        reactor.run()

    def stop(self):
        """Graceful shutdown — flush bars then stop reactor."""
        logger.info("Shutting down connector…")
        self._bar_builder.flush_all()
        if self._footprint:
            self._footprint.flush()
        if reactor.running:
            reactor.callFromThread(reactor.stop)

    # ── Connection ────────────────────────────────────────────────────────────

    def _connect(self):
        host = EndPoints.PROTOBUF_DEMO_HOST if self._demo else EndPoints.PROTOBUF_LIVE_HOST
        port = EndPoints.PROTOBUF_PORT

        logger.info(f"Connecting to {'DEMO' if self._demo else 'LIVE'} {host}:{port}")
        self._publisher.publish_ctrader_connection("connecting", self._backfill_state)

        self._client = Client(host, port, TcpProtocol)
        self._client.setConnectedCallback(self._on_connected)
        self._client.setDisconnectedCallback(self._on_disconnected)
        self._client.setMessageReceivedCallback(self._on_message)
        self._client.startService()

    def _on_connected(self, client):
        logger.info("TCP connected — authenticating application…")
        self._connected = True
        self._authenticated = False
        self._last_message_at = time.time()
        self._recycling_client = False
        self._publisher.publish_ctrader_connection("authenticating", self._backfill_state, int(self._last_message_at))

        req = ProtoOAApplicationAuthReq()
        req.clientId     = self._client_id
        req.clientSecret = self._client_secret
        deferred = client.send(req)
        deferred.addErrback(self._on_error)

    def _on_disconnected(self, client, reason):
        self._connected = False
        self._authenticated = False
        self._history_active = False
        self._history_windows = []
        self._history_series = {"BID": [], "ASK": []}
        self._history_active_request = None
        self._publisher.publish_ctrader_connection("disconnected", "interrupted", int(time.time()))
        # ctrader_open_api.Client is a Twisted ClientService and already retries
        # failed connections. Creating a new Client here duplicates its retry loop.
        logger.warning(f"Disconnected: {reason} — cTrader ClientService will retry the connection")

    # ── Message routing ───────────────────────────────────────────────────────

    def _on_message(self, client, message):
        self._last_message_at = time.time()
        msg_type = message.payloadType

        # App auth succeeded; ask which accounts this OAuth token grants access to.
        if msg_type == 2101:   # ProtoOAApplicationAuthRes
            logger.info("Application authenticated — checking OAuth account access…")
            req = ProtoOAGetAccountListByAccessTokenReq()
            req.accessToken = self._access_token
            d = client.send(req)
            d.addErrback(self._on_error)

        # OAuth token accepted → ensure it grants access to the configured account.
        elif msg_type == 2150:  # ProtoOAGetAccountListByAccessTokenRes
            accounts = [account for account in Protobuf.extract(message).ctidTraderAccount
                        if account.isLive == (not self._demo)]
            account_ids = [int(account.ctidTraderAccountId) for account in accounts]
            if not account_ids:
                logger.error("OAuth token returned no accounts for the selected cTrader environment.")
                return
            if self._account_id not in account_ids:
                selection = int(os.getenv("CTRADER_ACCOUNT_INDEX", "0"))
                if selection < 1 or selection > len(account_ids):
                    logger.error("OAuth token has no configured account match. Set CTRADER_ACCOUNT_INDEX to an authorized account position.")
                    return
                self._account_id = account_ids[selection - 1]
                logger.warning("Configured account is not authorized; using authorized account position %d of %d for %s mode.",
                               selection, len(account_ids), "demo" if self._demo else "live")
            logger.info("OAuth token grants access to the configured account — authorizing…")
            req = ProtoOAAccountAuthReq()
            req.ctidTraderAccountId = self._account_id
            req.accessToken = self._access_token
            d = client.send(req)
            d.addErrback(self._on_error)

        # Account authenticated → request symbol list to find XAUUSD ID
        elif msg_type == 2103:  # ProtoOAAccountAuthRes
            self._authenticated = True
            logger.info(f"Account {self._account_id} authenticated — fetching symbol list…")
            req = ProtoOASymbolsListReq()
            req.ctidTraderAccountId = self._account_id
            req.includeArchivedSymbols = False
            d = client.send(req)
            d.addErrback(self._on_error)

        # Symbol list received → find XAUUSD and subscribe to spots
        elif msg_type == 2115:  # ProtoOASymbolsListRes
            symbols = Protobuf.extract(message)
            for sym in symbols.symbol:
                if sym.symbolName.upper() == self._symbol_name.upper():
                    self._symbol_id = sym.symbolId
                    digits = int(getattr(sym, "digits", 2))
                    raw_timeframes = os.getenv("CTRADER_TIMEFRAMES", "1m,5m,15m")
                    timeframes = [tf.strip() for tf in raw_timeframes.split(",") if tf.strip()]
                    self._footprint = TickFootprintBuilder(self._publisher, timeframes, 10 ** -digits)
                    logger.info(f"Found {self._symbol_name} → symbolId={self._symbol_id}")
                    logger.info("cTrader tick footprint enabled: tick-count levels with estimated mid-price delta; no traded volume is supplied.")
                    self._subscribe_spots()
                    return
            logger.error(f"Symbol '{self._symbol_name}' not found in account symbol list!")

        # Live spot tick received
        elif msg_type == 2131:  # ProtoOASpotEvent
            self._handle_spot(Protobuf.extract(message))

        elif msg_type == 2146:  # ProtoOAGetTickDataRes
            self._handle_history(Protobuf.extract(message))

        # Error response
        elif msg_type == ProtoOAErrorRes().payloadType:
            err = Protobuf.extract(message)
            logger.error(f"API error: {err.errorCode} — {err.description}")
            if self._history_active:
                self._abort_history(f"cTrader API error {err.errorCode}: {err.description}")

    # ── Spot subscription ─────────────────────────────────────────────────────

    def _subscribe_spots(self):
        req = ProtoOASubscribeSpotsReq()
        req.ctidTraderAccountId = self._account_id
        req.symbolId.append(self._symbol_id)
        d = self._client.send(req)
        d.addCallback(lambda _: self._on_spots_subscribed())
        d.addErrback(self._on_error)

    def _on_spots_subscribed(self):
        logger.info("Subscribed to %s spot feed; starting seven-day Pepperstone backfill", self._symbol_name)
        if self._history_active:
            return
        self._connected = True
        self._history_active = True
        self._backfill_state = "running"
        self._publisher.publish_ctrader_connection("connected", self._backfill_state, int(self._last_message_at))
        end_ms = int(time.time() * 1000)
        start_ms = end_ms - 7 * 86400000
        self._history_series = {"BID": [], "ASK": []}
        self._history_bars = []
        self._history_prior_bid = None
        self._history_prior_ask = None
        from bar_builder import BarBuilder
        from tick_classifier import TickClassifier
        raw_timeframes = os.getenv("CTRADER_TIMEFRAMES", "1m,5m,15m,1h")
        timeframes = [tf.strip() for tf in raw_timeframes.split(",") if tf.strip()]
        self._history_classifier = TickClassifier()
        self._history_builder = BarBuilder(timeframes, lambda bar: self._history_bars.append(bar))
        # cTrader allows a maximum one-week request; split into daily windows
        # to keep response sizes bounded and stay below its request rate limit.
        start = start_ms
        while start < end_ms:
            end = min(end_ms, start + 86400000)
            self._history_windows.append((start, end))
            start = end
        self._send_next_history_request("BID")

    def _send_next_history_request(self, quote_type: str, end_override: int | None = None):
        if not self._history_windows:
            self._finish_history()
            return
        start_ms, end_ms = self._history_windows[0]
        if end_override is not None:
            end_ms = end_override
        request = ProtoOAGetTickDataReq()
        request.ctidTraderAccountId = self._account_id
        request.symbolId = self._symbol_id
        request.type = ProtoOAQuoteType.Value(quote_type)
        request.fromTimestamp = start_ms
        request.toTimestamp = end_ms
        self._history_active_request = (start_ms, end_ms, quote_type)
        self._client.send(request, responseTimeoutInSeconds=30).addErrback(self._on_error)

    def _handle_history(self, response):
        active = getattr(self, "_history_active_request", None)
        if not self._history_active or active is None:
            logger.warning("Received unexpected cTrader tick-history response")
            return
        start_ms, end_ms, quote_type = active
        rows = list(response.tickData)
        logger.info("Received cTrader %s history page: %d ticks, hasMore=%s",
                    quote_type, len(rows), bool(response.hasMore))
        decoded = []
        stamp = price = 0
        for index, item in enumerate(rows):
            if index == 0:
                stamp, price = int(item.timestamp), int(item.tick)
            else:
                stamp += int(item.timestamp)
                price += int(item.tick)
            decoded.append((stamp, price / 100000.0))
        if response.hasMore and decoded:
            oldest = min(ts for ts, _ in decoded)
            self._history_series[quote_type].extend(decoded)
            self._send_next_history_request(quote_type, oldest - 1)
            return
        self._history_series[quote_type].extend(decoded)
        if quote_type == "BID":
            self._send_next_history_request("ASK")
            return
        self._process_history_window()
        self._history_series = {"BID": [], "ASK": []}
        self._history_windows.pop(0)
        if self._history_windows:
            logger.info("Pepperstone backfill day complete; %d day window(s) remain", len(self._history_windows))
        self._send_next_history_request("BID")

    def _process_history_window(self):
        bids = self._history_series["BID"]
        asks = self._history_series["ASK"]
        bids.sort()
        asks.sort()
        i = j = 0
        while i < len(bids) or j < len(asks):
            if j >= len(asks) or (i < len(bids) and bids[i][0] <= asks[j][0]):
                timestamp_ms, self._history_prior_bid = bids[i]
                i += 1
            else:
                timestamp_ms, self._history_prior_ask = asks[j]
                j += 1
            bid, ask = self._history_prior_bid, self._history_prior_ask
            if bid is None or ask is None or bid <= 0 or ask <= 0:
                continue
            tick = self._history_classifier.classify(bid, ask)
            tick.update({"source": "pepperstone_ctrader", "ts": timestamp_ms // 1000})
            self._history_builder.process_tick(tick)

    def _finish_history(self):
        if not self._history_active:
            return
        # The final open bar is intentionally omitted; it remains live-owned.
        now = int(time.time())
        periods = {"1m": 60, "5m": 300, "15m": 900, "30m": 1800,
                   "1h": 3600, "4h": 14400}
        bars = [bar | {"data_origin": "historical_bid_ask_replay", "closed": True,
                       "received_at": now} for bar in self._history_bars
                if bar["time"] + periods.get(bar["tf"], 900) <= now]
        if not bars:
            self._abort_history("No completed bars were reconstructed from the requested history")
            return
        start = now - 7 * 86400
        published = self._publisher.publish_replay_bars(bars, start, now)
        marker_published = published and self._publisher.mark_ctrader_opportunities_pending(start, now)
        if marker_published:
            self._backfill_state = "complete"
        else:
            logger.error("Pepperstone history or opportunity marker could not be stored; retrying in 60 seconds")
            self._backfill_state = "retrying"
        self._history_active = False
        self._publisher.publish_ctrader_connection("connected", self._backfill_state, int(self._last_message_at))
        logger.info("Pepperstone history backfill complete: %d completed bars across seven days", len(bars))
        if not marker_published:
            reactor.callLater(60, self._on_spots_subscribed)

    # ── Tick handling ─────────────────────────────────────────────────────────

    def _handle_spot(self, event):
        """Retain partial quote updates; cTrader may send bid and ask separately."""
        self._last_spot_at = time.time()
        divisor = 100_000.0
        bid_updated = event.HasField("bid")
        ask_updated = event.HasField("ask")
        if bid_updated:
            self._latest_bid = event.bid / divisor
        if ask_updated:
            self._latest_ask = event.ask / divisor
        if self._latest_bid is None or self._latest_ask is None:
            return

        bid = self._latest_bid
        ask = self._latest_ask

        if bid <= 0 or ask <= 0:
            return

        # Classify the tick
        tick = self._classifier.classify(bid, ask)
        tick.update({
            "source": "pepperstone_ctrader",
            "delta_method": "midprice_tick_rule_estimate",
            "ts": int(event.timestamp / 1000) if event.HasField("timestamp") and event.timestamp else int(time.time()),
            "bid_updated": bid_updated,
            "ask_updated": ask_updated,
        })
        self._tick_count += 1

        # Publish latest tick to Redis (for live price display)
        self._publisher.publish_tick(tick)
        if self._footprint:
            self._footprint.process(tick)

        # Feed into bar builder (all timeframes)
        self._bar_builder.process_tick(tick)

        # Publish live (unclosed) bar snapshots periodically
        if self._tick_count % 10 == 0:
            for tf, bar in self._bar_builder.get_current_bars().items():
                if bar:
                    self._publisher.publish_live_bar(tf, bar)

        if self._tick_count % 500 == 0:
            logger.info(f"Tick #{self._tick_count:,} | {self._symbol_name} bid={bid:.2f} ask={ask:.2f}")

    def _on_error(self, failure):
        logger.error(f"Deferred error: {failure.getErrorMessage()}")
        if self._history_active:
            self._abort_history(failure.getErrorMessage())

    def _abort_history(self, reason: str):
        if not self._history_active:
            return
        logger.error("Seven-day cTrader backfill aborted and will retry: %s", reason)
        self._history_active = False
        self._history_active_request = None
        self._history_windows = []
        self._history_series = {"BID": [], "ASK": []}
        self._history_bars = []
        self._backfill_state = "retrying"
        self._publisher.publish_ctrader_connection("connected" if self._connected else "disconnected",
                                                   self._backfill_state, int(self._last_message_at))
        if self._connected:
            reactor.callLater(60, self._on_spots_subscribed)

    def _check_spot_connection(self):
        now = time.time()
        if not self._connected or self._recycling_client or not self._last_message_at:
            return
        age = now - self._last_message_at
        state = ("connected" if self._authenticated else "authenticating") if age < 90 else "stale"
        self._publisher.publish_ctrader_connection(state, self._backfill_state, int(self._last_message_at))
        if age < 90:
            return
        logger.error("No cTrader API messages for 90 seconds; restarting the existing ClientService")
        self._recycling_client = True
        client = self._client
        deferred = client.stopService()
        if hasattr(deferred, "addBoth"):
            deferred.addBoth(lambda _: reactor.callLater(2, client.startService))
        else:
            reactor.callLater(2, client.startService)
