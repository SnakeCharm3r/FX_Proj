<?php

namespace App\Services;

use App\Models\VariableOpportunity;
use Illuminate\Support\Facades\Redis;

class CTraderOpportunityService
{
    private const VERSION = 'ctrader_pressure_v1';
    private const SIGNALS = ['ABSORPTION_SEQUENCE', 'REVERSAL_CONFIRMED', 'CONTINUATION_CONFIRMED', 'FAILED_ABSORPTION_CONTINUATION'];

    public function processPending(): array
    {
        $raw = Redis::get('ctrader:xauusd:opportunities:pending');
        if (!$raw) {
            $retried = $this->retryFailed(app(VariableOpportunityService::class));
            return ['status' => $retried ? 'retrying_failed_telegram' : 'idle', 'recorded' => 0, 'sent' => $retried];
        }
        $range = json_decode($raw, true) ?: [];
        $start = (int) ($range['start'] ?? now()->timestamp - 7 * 86400);
        $end = (int) ($range['end'] ?? now()->timestamp);
        $bars = [];
        $first = \Carbon\CarbonImmutable::createFromTimestampUTC($start)->setTimezone('Africa/Dar_es_Salaam')->startOfDay();
        $last = \Carbon\CarbonImmutable::createFromTimestampUTC($end)->setTimezone('Africa/Dar_es_Salaam')->startOfDay();
        for ($day = $first; $day <= $last; $day = $day->addDay()) {
            foreach (['5m', '15m', '1h'] as $tf) {
                foreach (Redis::lrange('ctrader:xauusd:replay:'.$day->format('Y-m-d').':'.$tf, 0, 2199) as $encoded) {
                    $bar = json_decode($encoded, true);
                    if (is_array($bar) && isset($bar['time'])) $bars[$tf][(int) $bar['time']] = $bar;
                }
            }
        }
        if (count($bars['5m'] ?? []) < 20 || count($bars['15m'] ?? []) < 13) {
            return ['status' => 'waiting_for_complete_replay', 'recorded' => 0, 'sent' => 0];
        }
        $pressure = app(CTraderPressureLevelService::class)->analyse(
            array_values($bars['5m'] ?? []), array_values($bars['15m'] ?? []),
            array_values($bars['1h'] ?? []), $start, $end
        );
        $service = app(VariableOpportunityService::class);
        $recorded = $sent = 0;
        foreach ($pressure as $event) {
            if (!in_array($event['status'] ?? '', self::SIGNALS, true) || empty($event['resolved_at'])) continue;
            $direction = $event['result_direction'] ?? null;
            if (!in_array($direction, ['BUY', 'SELL'], true)) continue;
            $signalTime = (int) $event['resolved_at'];
            $signalBar = null;
            foreach ($bars['5m'] ?? [] as $bar) {
                if ((int) $bar['time'] <= $signalTime && (int) $bar['time'] + 300 > $signalTime) { $signalBar = $bar; break; }
            }
            if (!$signalBar) continue;
            $entry = (float) $signalBar['close'];
            $stop = $direction === 'BUY' ? (float) $event['zone_low'] - 0.1 : (float) $event['zone_high'] + 0.1;
            $risk = abs($entry - $stop);
            if ($risk <= 0) continue;
            $key = hash('sha256', implode(':', ['pepperstone_ctrader', 'XAUUSD', self::VERSION, $event['id'], $event['status']]));
            $row = VariableOpportunity::firstOrCreate(['evaluation_key' => $key], [
                'source' => 'pepperstone_ctrader', 'instrument' => 'XAUUSD', 'timeframe' => '5m',
                'strategy_version' => self::VERSION, 'candle_time' => $signalTime,
                'direction' => $direction, 'score' => 100, 'entry' => $entry, 'stop_loss' => $stop,
                'tp1' => $direction === 'BUY' ? $entry + $risk : $entry - $risk,
                'tp2' => $direction === 'BUY' ? $entry + 2 * $risk : $entry - 2 * $risk,
                'risk_points' => $risk, 'delta_pct' => (float) ($event['delta_pct'] ?? 0),
                'historical' => true, 'telegram_status' => 'historical',
                'evidence' => ['status' => $event['status'], 'status_label' => $event['status_label'] ?? $event['status'],
                    'reason' => $event['reason'] ?? '', 'delta' => (float) ($event['delta'] ?? 0),
                    'tick_count' => (int) ($event['tick_count'] ?? 0), 'delta_semantics' => 'estimated quote-tick direction count, not traded volume',
                    'pressure_zone' => ['low' => $event['zone_low'], 'high' => $event['zone_high']],
                    'candle' => array_intersect_key($signalBar, array_flip(['open', 'high', 'low', 'close'])),
                    'h1_context' => $event['h1_context'] ?? 'UNAVAILABLE', 'historical_backfill' => true],
            ]);
            $recorded++;
            if ($service->notify($row, true)) $sent++;
        }
        Redis::del('ctrader:xauusd:opportunities:pending');
        return ['status' => 'backfilled', 'recorded' => $recorded, 'sent' => $sent];
    }

    private function retryFailed(VariableOpportunityService $service): int
    {
        $rows = VariableOpportunity::where('source', 'pepperstone_ctrader')
            ->where('strategy_version', self::VERSION)->where('historical', true)
            ->where('telegram_status', 'failed')
            ->where(function ($query) { $query->whereNull('telegram_attempted_at')->orWhere('telegram_attempted_at', '<=', now()->subMinutes(5)); })
            ->orderBy('candle_time')->get();
        $sent = 0;
        foreach ($rows as $index => $row) {
            if ($index > 0) usleep(max(0, (int) config('orderflow.variable_historical_notify_delay_ms', 1100)) * 1000);
            if ($service->notify($row, true)) $sent++;
        }
        return $sent;
    }
}
