<?php

namespace App\Services;

use App\Models\VariableOpportunity;
use Illuminate\Support\Facades\Redis;

class CTraderOpportunityService
{
    private const VERSION = 'ctrader_pressure_v1';
    private const DELTA_VERSION = 'ctrader_delta_extreme_v1';
    private const SIGNALS = ['ABSORPTION_SEQUENCE', 'REVERSAL_CONFIRMED', 'CONTINUATION_CONFIRMED', 'FAILED_ABSORPTION_CONTINUATION'];

    public function queueRecentBackfill(): array
    {
        $coverage=json_decode(Redis::get('ctrader:xauusd:replay:coverage')?:'{}',true)?:[];
        $start=(int)($coverage['start']??0);$end=(int)($coverage['end']??0);
        $completed=(int)($coverage['completed_at']??0);
        if($start<=0||$end<=$start||$completed<now()->timestamp-7*86400)
            return ['status'=>'no_recent_complete_backfill'];
        Redis::set('ctrader:xauusd:opportunities:pending',json_encode(['start'=>$start,'end'=>$end]));
        return ['status'=>'queued','start'=>$start,'end'=>$end];
    }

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
        if (count($bars['5m'] ?? []) < 1)
            return ['status' => 'waiting_for_five_minute_replay', 'recorded' => 0, 'sent' => 0];
        $pressure = count($bars['5m'] ?? []) >= 20 && count($bars['15m'] ?? []) >= 13
            ? app(CTraderPressureLevelService::class)->analyse(
                array_values($bars['5m'] ?? []), array_values($bars['15m'] ?? []),
                array_values($bars['1h'] ?? []), $start, $end
            ) : [];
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
        $deltaRecorded = $deltaSent = 0;
        $deltaBars = array_values($bars['5m'] ?? []);
        usort($deltaBars, fn($a,$b)=>(int)($a['time']??0)<=>(int)($b['time']??0));
        foreach ($deltaBars as $bar) {
            if((int)($bar['time']??0)<$start||(int)($bar['time']??0)>=$end)continue;
            if (!$this->qualifiesAsExtreme($bar)) continue;
            $row = $this->saveDeltaExtreme($bar, true);
            if (!$row) continue;
            if($row->wasRecentlyCreated){
                if($deltaRecorded>0)usleep(max(0,(int)config('orderflow.variable_historical_notify_delay_ms',1100))*1000);
                $deltaRecorded++;
            }
            if ($service->notify($row, true)) $deltaSent++;
        }
        Redis::del('ctrader:xauusd:opportunities:pending');
        return ['status' => 'backfilled', 'recorded' => $recorded, 'sent' => $sent,
            'delta_extremes_recorded' => $deltaRecorded, 'delta_extremes_sent' => $deltaSent];
    }

    /** Scan recent completed live-owned bars on every watcher cycle. */
    public function processLive(): array
    {
        $now=now()->timestamp;
        $status=json_decode(Redis::get('ctrader:xauusd:connection:status')?:'{}',true)?:[];
        $tick=json_decode(Redis::get('ctrader:xauusd:tick:latest')?:'{}',true)?:[];
        $tickAt=(int)($tick['ts']??0);
        if(!in_array($status['state']??'', ['connected','authenticating'],true)
            ||$tickAt<=$now-90||$tickAt>$now+5)
            return ['status'=>'waiting_for_fresh_feed','recorded'=>0,'sent'=>0];

        $service=app(VariableOpportunityService::class);$recorded=$sent=0;
        foreach(Redis::lrange('ctrader:xauusd:bars:5m',0,29) as $encoded){
            $bar=json_decode($encoded,true);
            if(!is_array($bar)||!$this->qualifiesAsExtreme($bar))continue;
            $closedAt=(int)$bar['time']+300;
            if($closedAt>$now||$now-$closedAt>900)continue;
            $row=$this->saveDeltaExtreme($bar,false);
            if(!$row)continue;
            if($row->wasRecentlyCreated)$recorded++;
            if($service->notify($row))$sent++;
        }
        return ['status'=>'watching','recorded'=>$recorded,'sent'=>$sent,
            'threshold_pct'=>(float)config('orderflow.ctrader_delta_extreme_threshold',10)];
    }

    private function qualifiesAsExtreme(array $bar): bool
    {
        if(!isset($bar['time'],$bar['close']))return false;
        $buy=(float)($bar['buy_vol']??0);$sell=(float)($bar['sell_vol']??0);
        $volume=$buy+$sell;
        $delta=(float)($bar['delta']??($buy-$sell));
        if($volume<=0)return false;
        $share=100*$delta/$volume;
        $threshold=max(0.1,(float)config('orderflow.ctrader_delta_extreme_threshold',10));
        return $share>=$threshold||$share<=-$threshold;
    }

    private function saveDeltaExtreme(array $bar,bool $historical): ?VariableOpportunity
    {
        if(!$this->qualifiesAsExtreme($bar))return null;
        $time=(int)$bar['time'];$close=(float)$bar['close'];
        $buy=(float)($bar['buy_vol']??0);$sell=(float)($bar['sell_vol']??0);
        $volume=$buy+$sell;$delta=(float)($bar['delta']??($buy-$sell));
        $deltaPct=100*$delta/$volume;$overbought=$deltaPct>0;
        $status=$overbought?'OVERBOUGHT':'OVERSOLD';$direction=$overbought?'SELL':'BUY';
        $threshold=(float)config('orderflow.ctrader_delta_extreme_threshold',10);
        $key=hash('sha256',implode(':',['pepperstone_ctrader','XAUUSD',self::DELTA_VERSION,$time]));
        return VariableOpportunity::firstOrCreate(['evaluation_key'=>$key],[
            'source'=>'pepperstone_ctrader','instrument'=>'XAUUSD','timeframe'=>'5m',
            // Keep the chart query's cTrader strategy scope; the evaluation key distinguishes this rule.
            'strategy_version'=>self::VERSION,'candle_time'=>$time,'direction'=>$direction,'score'=>100,
            // These legacy level columns hold the signal price. This finding is not a trade with SL/TP.
            'entry'=>$close,'stop_loss'=>$close,'tp1'=>$close,'tp2'=>$close,'risk_points'=>0,
            'delta_pct'=>$deltaPct,'historical'=>$historical,
            'telegram_status'=>$historical?'historical':'pending',
            'evidence'=>[
                'signal_type'=>'delta_extreme','status'=>$status,
                'status_label'=>$overbought?'Overbought delta':'Oversold delta',
                'reason'=>sprintf('Estimated quote-tick delta reached %+.1f%%, meeting the configured ±%.1f%% threshold.',$deltaPct,$threshold),
                'delta'=>$delta,'tick_count'=>(int)round($volume),
                'delta_semantics'=>'midprice quote-tick direction estimate, not executed trade volume',
                'threshold_pct'=>$threshold,'signal_price'=>$close,
                'candle'=>array_intersect_key($bar,array_flip(['open','high','low','close'])),
                'data_origin'=>$bar['data_origin']??($historical?'historical_bid_ask_replay':'live_cTrader_feed'),
            ],
        ]);
    }

    private function retryFailed(VariableOpportunityService $service): int
    {
        $rows = VariableOpportunity::where('source', 'pepperstone_ctrader')
            ->where('strategy_version', self::VERSION)
            ->where('telegram_status', 'failed')
            ->where(function ($query) { $query->whereNull('telegram_attempted_at')->orWhere('telegram_attempted_at', '<=', now()->subMinutes(5)); })
            ->orderBy('candle_time')->get();
        $sent = 0;
        foreach ($rows as $index => $row) {
            if ($index > 0) usleep(max(0, (int) config('orderflow.variable_historical_notify_delay_ms', 1100)) * 1000);
            if ($service->notify($row, (bool)$row->historical)) $sent++;
        }
        return $sent;
    }
}
