<?php

namespace App\Http\Controllers;

use App\Services\AbsorptionSequenceService;
use App\Services\CTraderPressureLevelService;
use App\Services\MarketParticipationService;
use App\Services\StrategyDryRunService;
use App\Services\VariableOpportunityService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;

class VariableOpportunityController extends Controller
{
    public function data(Request $request,VariableOpportunityService $opportunities,StrategyDryRunService $replay,
        CTraderPressureLevelService $pressureLevelService)
    {
        $input=$request->validate(['date'=>'sometimes|date_format:Y-m-d','days'=>'sometimes|integer|min:1|max:7',
            'tf'=>'sometimes|in:5m,15m,1h','price_source'=>'sometimes|in:mt5_broker,GC_futures,ctrader_xauusd',
            'delta_source'=>'sometimes|in:clusterdelta_gc,ctrader_estimate']);
        $priceSource=$input['price_source']??'ctrader_xauusd';
        $deltaSource=$input['delta_source']??'ctrader_estimate';
        $tf=$input['tf']??'5m';$days=(int)($input['days']??7);
        $date=$input['date']??now('Africa/Dar_es_Salaam')->format('Y-m-d');
        $lastDay=CarbonImmutable::parse($date.' 00:00:00','Africa/Dar_es_Salaam');
        $start=$lastDay->subDays($days-1)->utc()->timestamp;$end=$lastDay->addDay()->utc()->timestamp;
        $dataStart=$start-86400;
        $archiveDates=[];
        for($cursor=CarbonImmutable::createFromTimestampUTC($dataStart)->startOfDay();$cursor->timestamp<$end;$cursor=$cursor->addDay())
            $archiveDates[]=$cursor->format('Y-m-d');
        $archive=function(string $kind,?string $timeframe=null)use($archiveDates,$replay,$dataStart,$end,$tf):array{
            $timeframe??=$tf;
            $bars=[];
            foreach($archiveDates as $archiveDate){
                foreach($replay->archive($kind,$archiveDate,$timeframe) as $bar){
                    if($bar['time']>=$dataStart&&$bar['time']<$end)$bars[$bar['time']]=$bar;
                }
            }
            ksort($bars);return $bars;
        };

        if($priceSource==='ctrader_xauusd'&&$deltaSource==='ctrader_estimate'){
            $rows=\App\Models\VariableOpportunity::where('source','pepperstone_ctrader')
                ->where('instrument','XAUUSD')->where('timeframe',$tf)->where('strategy_version','ctrader_pressure_v1')
                ->whereBetween('candle_time',[$start,$end-1])->orderBy('candle_time')->get();
        }else{
            $rows=$opportunities->scope()->where('timeframe',$tf)->whereBetween('candle_time',[$start,$end-1])
                ->orderBy('candle_time')->get();
        }
        $footprintBars=$archive('footprint');
        try{
            foreach(app(\App\Services\FootprintService::class)->bars($tf,500) as $bar){
                if($bar['time']>=$dataStart&&$bar['time']<$end&&$bar['time']<=now()->timestamp)$footprintBars[$bar['time']]=$bar;
            }
        }catch(\Throwable){}
        $brokerBars=$archive('broker');
        try{
            foreach(app(\App\Services\MarketDataService::class)->storedBars($tf,500) as $raw){
                $bar=json_decode($raw,true);
                if(($bar['price_source']??'')==='mt5_broker'&&$bar['time']>=$dataStart&&$bar['time']<$end&&$bar['time']<=now()->timestamp)
                    $brokerBars[$bar['time']]=$bar;
            }
        }catch(\Throwable){}
        $ctraderBars=$this->ctraderBars($tf,$dataStart,$end);
        $pressureLevels=[];
        if($priceSource==='ctrader_xauusd'&&$deltaSource==='ctrader_estimate'){
            $m5Bars=$tf==='5m'?$ctraderBars:$this->ctraderBars('5m',$dataStart,$end);
            $m15Bars=$tf==='15m'?$ctraderBars:$this->ctraderBars('15m',$dataStart,$end);
            $h1Bars=$tf==='1h'?$ctraderBars:$this->ctraderBars('1h',$dataStart,$end);
            $pressureLevels=$pressureLevelService->analyse(array_values($m5Bars),array_values($m15Bars),
                array_values($h1Bars),$start,$end);
        }
        ksort($brokerBars);ksort($footprintBars);

        $inRange=fn($bar)=>$bar['time']>=$start&&$bar['time']<$end;
        $displayFootprints=array_filter($footprintBars,$inRange);
        $displayBroker=array_filter($brokerBars,$inRange);
        $displayCTrader=array_filter($ctraderBars,$inRange);
        $ctraderReplayBars=array_filter($displayCTrader,fn($bar)=>($bar['data_origin']??'')==='historical_bid_ask_replay');
        $bars=match($priceSource){
            'GC_futures'=>$displayFootprints,
            'ctrader_xauusd'=>$displayCTrader,
            default=>$displayBroker,
        };
        $orderflow=$brokerBars;
        foreach($footprintBars as $time=>$bar){
            if(isset($orderflow[$time])){
                // Keep the selected broker candle geometry aligned with the chart, but
                // replace its aggregate order flow with the authoritative native totals.
                $flowKeys=array_flip(['ask','bid','buy_vol','sell_vol','volume','delta','levels','tick_size','source_totals_match']);
                $orderflow[$time]=array_replace($orderflow[$time],array_intersect_key($bar,$flowKeys));
            }else $orderflow[$time]=$bar;
            $orderflow[$time]['orderflow_source']='native_footprint';
        }
        ksort($orderflow);
        $orderflow=array_values(array_filter(array_map(function($bar){
            if(!isset($bar['buy_vol'],$bar['sell_vol'])){
                if(!isset($bar['ask'],$bar['bid']))return null;
                $bar['buy_vol']=$bar['ask'];$bar['sell_vol']=$bar['bid'];
            }
            $bar['volume']=(float)$bar['buy_vol']+(float)$bar['sell_vol'];
            $bar['delta']=(float)($bar['delta']??($bar['buy_vol']-$bar['sell_vol']));
            $bar['closed']=(bool)($bar['closed']??true);
            return $bar;
        },$orderflow)));
        if($deltaSource==='ctrader_estimate'){
            $orderflow=array_values(array_map(function($bar){
                $bar['orderflow_source']='pepperstone_ctrader_estimate';
                $bar['volume_semantics']='tick_count_not_traded_volume';
                $bar['delta_method']='midprice_tick_rule_estimate';
                $bar['volume']=(int)($bar['buy_vol']??0)+(int)($bar['sell_vol']??0);
                $bar['delta']=(int)($bar['delta']??(($bar['buy_vol']??0)-($bar['sell_vol']??0)));
                return $bar;
            },$displayCTrader));
        }
        $probable=$deltaSource==='clusterdelta_gc'
            ?array_values(array_filter($this->probableSetups($orderflow,$tf),
                fn($row)=>$row['candle_time']>=$start&&$row['candle_time']<$end))
            :[];
        $savedTimes=array_fill_keys($rows->pluck('candle_time')->map(fn($time)=>(int)$time)->all(),true);
        $probable=array_values(array_filter($probable,fn($row)=>!isset($savedTimes[$row['candle_time']])));
        $delta=array_values(array_map(fn($bar)=>['time'=>(int)$bar['time'],'value'=>(float)$bar['delta'],
            'volume'=>(float)$bar['volume'],'delta_pct'=>$bar['volume']>0?round(100*$bar['delta']/$bar['volume'],1):0,
            'source'=>$bar['orderflow_source']??(isset($bar['levels'])?'native_footprint':'clusterdelta_bridge'),
            'delta_method'=>$bar['delta_method']??'executed_volume_delta',
            'volume_semantics'=>$bar['volume_semantics']??'traded_volume',
            'data_origin'=>$bar['data_origin']??'live_clusterdelta_bridge'],
            array_values(array_filter($orderflow,$inRange))));
        $candles=array_values(array_map(fn($bar)=>array_intersect_key($bar,array_flip(['time','open','high','low','close'])),$bars));
        $latest=$bars?end($bars):null;
        $ctraderTick=$this->ctraderLatestTick();
        $ctraderConnection=$this->ctraderConnection();
        $lastReceipt=$priceSource==='ctrader_xauusd'?($ctraderTick['ts']??null):($latest['received_at']??null);
        $fpLatest=$footprintBars?end($footprintBars):null;$fpReceipt=$fpLatest['received_at']??null;
        $flowLatest=$orderflow?end($orderflow):null;
        $flowReceipt=$deltaSource==='ctrader_estimate'?($ctraderTick['ts']??null):($flowLatest['received_at']??$fpReceipt);
        $deltaFresh=$flowReceipt!==null&&$flowReceipt<=now()->timestamp+5&&now()->timestamp-$flowReceipt<60;
        $chartFresh=$lastReceipt!==null&&$lastReceipt<=now()->timestamp+5&&now()->timestamp-$lastReceipt<60;
        $deltaSourceLabel=$deltaSource==='ctrader_estimate'?'Pepperstone cTrader estimated tick delta':'ClusterDelta GC traded-volume delta';

        return response()->json(['date'=>$date,'days'=>$days,'timeframe'=>$tf,'timezone'=>'Africa/Dar_es_Salaam',
            'price_source'=>$priceSource,'delta_source'=>$deltaSource,'orderflow_source'=>$deltaSourceLabel,
            'ctrader_delta_extreme_threshold'=>(float)config('orderflow.ctrader_delta_extreme_threshold',10),
            'delta_method'=>$deltaSource==='ctrader_estimate'?'midprice_tick_rule_estimate':'executed_volume_delta',
            'volume_semantics'=>$deltaSource==='ctrader_estimate'?'tick_count_not_traded_volume':'traded_volume',
            'period_start'=>$start,'period_end'=>$end,
            'strategy'=>VariableOpportunityService::VERSION,'enabled'=>config('orderflow.variable_opportunities_enabled'),
            'telegram_enabled'=>config('orderflow.external_alerts_enabled'),
            'feed_fresh'=>$deltaFresh,'chart_fresh'=>$chartFresh,
            'connection_connected'=>$ctraderConnection['connected'],'connection_state'=>$ctraderConnection['state'],
            'backfill_state'=>$ctraderConnection['backfill_state'],
            'chart_received_at'=>$lastReceipt,
            'coverage'=>['chart_bars'=>count($bars),'footprint_bars'=>count($displayFootprints),
                'bridge_delta_bars'=>count($displayBroker),'ctrader_bars'=>count($displayCTrader),
                'ctrader_replay_bars'=>count($ctraderReplayBars),
                'delta_bars'=>count($delta),
                'matching_candle_times'=>count(array_intersect_key($displayBroker,$displayFootprints)),
                'footprint_start'=>$displayFootprints?(int)array_key_first($displayFootprints):null,
                'footprint_end'=>$displayFootprints?(int)array_key_last($displayFootprints):null],
            'candles'=>$candles,'delta'=>$delta,'pressure_levels'=>$pressureLevels,
            'pressure_method'=>$deltaSource==='ctrader_estimate'?[
                'source'=>'Pepperstone cTrader estimated quote-tick delta',
                'level'=>'Completed M15 bar with delta-share shift versus trailing median; price band uses that bar OHLC range.',
                'shift_lookback'=>(int)config('orderflow.ctrader_pressure_lookback',12),
                'minimum_shift_percentage_points'=>(float)config('orderflow.ctrader_pressure_shift_pp',5),
                'm5_confirmation'=>'Existing AbsorptionSequenceService plus two-bar acceptance beyond the M15 zone.',
                'volume_semantics'=>'tick_count_not_traded_volume',
            ]:null,
            'probable_setups'=>$probable,'opportunities'=>$rows,
            'summary'=>['total'=>$rows->count(),'buy'=>$rows->where('direction','BUY')->count(),
                'sell'=>$rows->where('direction','SELL')->count(),'sent'=>$rows->where('telegram_status','sent')->count(),
                'probable'=>count($probable),'probable_buy'=>count(array_filter($probable,fn($row)=>$row['direction']==='BUY')),
                'probable_sell'=>count(array_filter($probable,fn($row)=>$row['direction']==='SELL'))],
            'rule_description'=>['25'=>'Directional delta with volume at least 1.5x normal',
                '75'=>'Completed M5 absorption sequence; chart probability only',
                'saved'=>'Saved opportunities retain their original 25 / 50 / 75 / 100% rule score.']
        ])->header('Cache-Control','no-store');
    }

    private function ctraderBars(string $tf,int $start,int $end): array
    {
        try{
            $bars=[];
            foreach(Redis::lrange("ctrader:xauusd:bars:{$tf}",0,2199) as $raw){
                $bar=json_decode($raw,true);
                if(is_array($bar)&&isset($bar['time'])&&$bar['time']>=$start&&$bar['time']<$end)
                    $bars[(int)$bar['time']]=$bar;
            }
            $day=CarbonImmutable::createFromTimestampUTC($start)->setTimezone('Africa/Dar_es_Salaam')->startOfDay();
            $lastDay=CarbonImmutable::createFromTimestampUTC(max($start,$end-1))->setTimezone('Africa/Dar_es_Salaam')->startOfDay();
            for(;$day<=$lastDay;$day=$day->addDay()){
                $key='ctrader:xauusd:replay:'.$day->format('Y-m-d').':'.$tf;
                foreach(Redis::lrange($key,0,2199) as $raw){
                    $bar=json_decode($raw,true);
                    if(is_array($bar)&&isset($bar['time'])&&$bar['time']>=$start&&$bar['time']<$end)
                        $bars[(int)$bar['time']]=$bar;
                }
            }
            $raw=Redis::get("ctrader:xauusd:bars:live:{$tf}");
            $live=$raw?json_decode($raw,true):null;
            if(is_array($live)&&isset($live['time'])&&$live['time']>=$start&&$live['time']<$end)
                $bars[(int)$live['time']]=$live;
            ksort($bars);
            return $bars;
        }catch(\Throwable){return [];}
    }

    private function ctraderLatestTick(): ?array
    {
        try{$raw=Redis::get('ctrader:xauusd:tick:latest');$tick=$raw?json_decode($raw,true):null;}
        catch(\Throwable){return null;}
        return is_array($tick)?$tick:null;
    }

    private function ctraderConnection(): array
    {
        try{$raw=Redis::get('ctrader:xauusd:connection:status');$state=$raw?json_decode($raw,true):null;}
        catch(\Throwable){$state=null;}
        $last=(int)($state['last_message_at']??0);
        return ['state'=>$state['state']??'unknown','backfill_state'=>$state['backfill_state']??'unknown',
            'connected'=>in_array(($state['state']??''),['connected','authenticating'],true)
                &&$last>0&&now()->timestamp-$last<90];
    }

    private function probableSetups(array $bars,string $tf): array
    {
        $history=[];$rows=[];$participation=app(MarketParticipationService::class);
        $absorption=app(AbsorptionSequenceService::class);
        $period=['5m'=>300,'15m'=>900,'1h'=>3600][$tf];$previousTime=null;
        foreach($bars as $bar){
            if(!($bar['closed']??false)||$bar['time']>=now()->timestamp)continue;
            if($previousTime!==null&&$bar['time']-$previousTime>$period*2)$history=[];
            $previousTime=(int)$bar['time'];
            $history[]=$bar;
            // Both filters use short rolling lookbacks. Keeping a bounded window makes a
            // seven-day M5 replay linear without changing the evidence they evaluate.
            $window=array_slice($history,-40);
            $state=$participation->analyse($window,$tf);$flow=$state['flow']??'BALANCED';
            if(!in_array($flow,['BUY_DOMINANT','SELL_DOMINANT'],true))continue;
            $direction=$flow==='BUY_DOMINANT'?'BUY':'SELL';$sequence=null;
            if($tf==='5m'){
                $evidence=$absorption->analyse($window,'5m');
                if(($evidence['qualified']??false)&&$evidence['direction']===$direction)$sequence=$evidence;
            }
            $score=$sequence?75:(($state['state']??'')==='INCREASED'?25:0);
            if($score===0)continue;
            $rows[]=['id'=>'probable-'.$tf.'-'.$bar['time'],'candle_time'=>(int)$bar['time'],
                'direction'=>$direction,'score'=>$score,'delta'=>(float)$bar['delta'],
                'delta_pct'=>round(100*(float)$state['delta_share'],1),'volume'=>(float)$state['volume'],
                'volume_ratio'=>$state['ratio'],'participation'=>$state['state'],'sequence'=>$sequence['type']??null,
                'reason'=>$sequence?($sequence['reason']??'Completed M5 absorption sequence.')
                    :sprintf('%s delta with volume %.2fx the rolling median.',strtolower(str_replace('_',' ',$flow)),(float)$state['ratio']),
                'source'=>isset($bar['orderflow_source'])?'native_footprint':'clusterdelta_bridge'];
        }
        return $rows;
    }
}
