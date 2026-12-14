# Pepperstone cTrader XAUUSD quote-tick footprint

This is a separate feed from ClusterDelta. It writes only to the `ctrader:xauusd:*` Redis namespace and is displayed at `/orderflow/ctrader-footprint`. The existing ClusterDelta GC footprint exporter, Redis keys, API and page remain the source for executed bid/ask futures volume.

## Data semantics

cTrader Open API supplies XAUUSD bid/ask quote updates, tick-count trendbars and (when the broker exposes it) live depth quotes. The tick data does not include executed trade size or aggressor-side volume. The cTrader page therefore labels bid/ask values as quote-update counts and calculates estimated delta from up/down midpoint changes using the tick rule. This is a broker quote-activity proxy, not traded-volume delta or an exchange footprint.

Each price row stores bid quote updates, ask quote updates, estimated up ticks, estimated down ticks and their signed difference. Price rows use the symbol's reported digits. Developing bars refresh in Redis; completed bars are retained as a 100-bar cache per timeframe. Data expires after seven days without new writes.


## Authentication and configuration

The Python service loads `python-ingestion/.env` plus the ignored local overlay `python-ingestion/.env.credentials`. The overlay may set `ACCESS_TOKEN`, `REFRESH_TOKEN`, `CTRADER_ENABLED=true`, `CTRADER_ACCOUNT_INDEX=1` and `CTRADER_TIMEFRAMES=1m,5m,15m`. Account selection is one-based within token-authorized accounts for the chosen demo/live environment; an explicitly configured `ACCOUNT_ID` takes precedence when authorized.

The dedicated `goldflow-ctrader.service` runs alongside the ClusterDelta forwarder. It does not change Laravel's `ORDERFLOW_CONNECTOR`, nor does it write into ClusterDelta keys. Install the user unit definitions using the existing GoldFlow service installer before enabling the new service on a host.

## Read API

- `GET /api/ctrader/footprint?tf=1m&bars=12` returns the current quote-tick footprint and recent completed bars.
- `GET /orderflow/ctrader-footprint` displays the same feed separately from the ClusterDelta footprint page.

The response includes `delta_method=midprice_tick_rule_estimate`, `volume_semantics=quote_update_count_not_traded_volume`, and freshness metadata. Missing or stale data is reported directly; the app does not synthesize quote levels.

## Opportunity chart findings and Telegram

The cTrader opportunity scanner evaluates completed live M5 bars on every `ctrader:process-opportunities` watcher cycle. A signed estimated delta share at or above `OF_CTRADER_DELTA_EXTREME_THRESHOLD` is recorded as OVERBOUGHT; a share at or below its negative is recorded as OVERSOLD. The default threshold is 10%. Each finding is stored once per candle, marked on the opportunity chart at its candle, and includes the signal close price, estimated delta, and quote-tick count. It is a data finding, not an entry instruction.

When a cTrader history backfill completes, the same threshold is evaluated over its completed M5 bars. Matching findings are stored and sent once to Telegram with a historical-backfill label. Telegram delivery requires `OF_EXTERNAL_ALERTS_ENABLED=true` and valid Telegram configuration. Messages identify the price and EAT candle time; cTrader delta remains a quote-tick estimate rather than executed trade volume.

To explicitly replay and notify all qualifying OB/OS findings from the latest complete cTrader history window, run `php artisan ctrader:process-opportunities --backfill`. Evaluation keys make repeated runs idempotent.
