<?php

namespace App\Services;

use App\Models\AlertLog;
use App\Models\Setup;
use App\Models\VariableOpportunity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class VariableOpportunityService
{
    public const VERSION='footprint_primary_v2';
    public const LEGACY_VERSION='variable_orderflow_v1';

    public function __construct(private StrategyDryRunService $replay,private SetupBuilderService $levels,
        private AlertDispatchService $alerts,private SignalClassificationService $classifier) {}

    public function scope()
    {
        return VariableOpportunity::where('source',config('orderflow.connector'))
            ->where('instrument',config('clusterdelta.instrument','GC'))
            ->whereIn('strategy_version',[self::VERSION,self::LEGACY_VERSION]);
    }

    /** Store the exact replay candidates, independently of strict setup approval. */
    public function record(array $brokerBars,array $footprints,array $h1,bool $historical,
        ?int $eligibleStart=null,?int $eligibleEnd=null): array
    {
        $footprints=array_values(array_filter($footprints,fn($bar)=>($bar['source_totals_match']??false)===true));
        usort($footprints,fn($a,$b)=>$a['time']<=>$b['time']);
        $brokerBars=array_column($brokerBars,null,'time');$frames=array_column($footprints,null,'time');$recorded=[];
        $zones=app(PriceZoneDetector::class)->detect($h1,now()->timestamp);
        $segmentStart=0;$previousTime=null;
        foreach($footprints as $index=>$bar){
            $time=(int)$bar['time'];$end=$time+300;$now=now()->timestamp;
            if($previousTime!==null&&$time-$previousTime>600)$segmentStart=$index;
            $previousTime=$time;
            if(($eligibleStart!==null&&$time<$eligibleStart)||($eligibleEnd!==null&&$time>=$eligibleEnd))continue;
            if(!($bar['closed']??false)||$end>$now)continue;
            if(!$historical&&($now-$end>(int)config('orderflow.variable_catchup_seconds',86400)
                ||(int)($bar['received_at']??0)>$now+5))continue;
            $prefix=array_slice($footprints,$segmentStart,$index-$segmentStart+1);
            $candidate=$this->replay->potential($prefix,$zones,$h1);
            if(!$candidate||!$candidate['notable']||$candidate['rule_completion']<config('orderflow.variable_min_rules',25))continue;
            $metrics=app(OrderflowMetricsService::class)->computeFromBars($prefix,'5m',20,true);
            $features=app(SetupEngineService::class)->footprintFeatures($bar+['levels'=>[]],$frames[$time-300]??null,
                (float)($bar['tick_size']??.1));
            $trend=app(H1TrendService::class)->assess($end,$h1);
            [$entry,$stop,$tp1,$tp2]=$this->levels->referenceLevels($metrics,$candidate['direction']);
            $risk=round(abs($entry-$stop),2);
            $broker=$brokerBars[$time]??null;
            $comparison=$broker?['status'=>'available','broker_close'=>(float)$broker['close'],
                'gc_close'=>(float)$bar['close'],'price_basis'=>round((float)$bar['close']-(float)$broker['close'],8),
                'broker_received_at'=>$broker['received_at']??null,
                'broker_fresh'=>$this->fresh((int)($broker['received_at']??0))]:['status'=>'unavailable'];

            // Classify signal with false positive and zone penetration detection
            $classification=$this->classifier->classifySignal($bar,$prefix,$zones,$candidate['direction']);

            $key=hash('sha256',implode(':',[config('orderflow.connector'),config('clusterdelta.instrument','GC'),
                '5m',self::VERSION,$time]));
            $native=($bar['orderflow_source']??'')==='native_footprint'
                ||($bar['price_source']??'')==='GC_futures';
            $opportunity=VariableOpportunity::firstOrCreate(['evaluation_key'=>$key],[
                'source'=>config('orderflow.connector'),'instrument'=>config('clusterdelta.instrument','GC'),
                'timeframe'=>'5m','strategy_version'=>self::VERSION,'candle_time'=>$time,
                'direction'=>$candidate['direction'],'score'=>$candidate['rule_completion'],'entry'=>$entry,
                'stop_loss'=>$stop,'tp1'=>$tp1,'tp2'=>$tp2,'risk_points'=>$risk,'delta_pct'=>$candidate['delta_pct'],
                'historical'=>$historical,'telegram_status'=>$historical?'historical':'pending',
                'evidence'=>$candidate+['cvd'=>$metrics['cvd'],'cvd_divergence'=>$metrics['cvd_divergence'],
                    'absorption'=>$metrics['absorption_evidence'],'footprint'=>$features,
                    'footprint_status'=>$native?'authoritative native footprint':'validated ClusterDelta bridge aggregate',
                    'orderflow_source'=>$native?'native_footprint':'clusterdelta_bridge',
                    'price_source'=>$native?'GC_futures':'mt5_broker','broker_comparison'=>$comparison,
                    'h1_trend'=>$trend['direction'],'with_h1_trend'=>$trend['direction']===$candidate['direction'],
                    'candle'=>array_intersect_key($bar,array_flip(['open','high','low','close'])),
                    'strict_risk_limit'=>config('orderflow.live_max_stop_points',5),
                    'strict_risk_passed'=>$risk<=config('orderflow.live_max_stop_points',5),
                    'levels_basis'=>$native
                        ?'GC futures footprint close; stop beyond the GC signal candle plus configured buffer'
                        :'MT5 broker candle with ClusterDelta bridge totals; stop beyond the signal candle plus configured buffer',
                    'entry_approved'=>false,'observed_at'=>$now,'signal_classification'=>$classification]]);
            $recorded[$opportunity->id]=$opportunity;
        }
        return array_values($recorded);
    }

    public function historical(string $date,bool $send=false): array
    {
        $day=CarbonImmutable::parse($date.' 00:00:00','Africa/Dar_es_Salaam');
        $start=$day->utc()->timestamp;$end=$day->addDay()->utc()->timestamp;$warmup=$start-86400;
        $broker=$this->archivedRange('broker','5m',$warmup,$end);
        $native=array_map(fn($bar)=>app(FootprintService::class)->analysisBar($bar),
            $this->archivedRange('footprint','5m',$warmup,$end));
        $orderflow=$this->mergeOrderflow($broker,$native);
        $h1=$this->archivedRange('footprint','1h',$start-7*86400,$end);
        $rows=$this->record($broker,$orderflow,$h1,true,$start,$end);
        $sent=0;
        if($send)foreach($rows as $index=>$row){
            if($index>0)usleep(max(0,(int)config('orderflow.variable_historical_notify_delay_ms',1100))*1000);
            if($this->notify($row,true))$sent++;
        }
        return ['date'=>$date,'timezone'=>'Africa/Dar_es_Salaam','recorded'=>count($rows),'sent'=>$sent,
            'ids'=>array_map(fn($r)=>$r->id,$rows)];
    }

    public function live(): array
    {
        if(!config('orderflow.variable_opportunities_enabled'))return ['status'=>'disabled','recorded'=>0,'sent'=>0];
        $footprints=app(FootprintService::class);
        $frames=array_map(fn($bar)=>$footprints->analysisBar($bar),$footprints->bars('5m',300));
        $broker=array_map(fn($raw)=>json_decode($raw,true),app(MarketDataService::class)->storedBars('5m',300));
        $broker=array_values(array_filter($broker,'is_array'));
        $orderflow=$this->mergeOrderflow($broker,$frames);
        $minimum=(int)config('orderflow.participation_min_samples',10)+1;
        if(count(array_filter($orderflow,fn($bar)=>($bar['closed']??false)))<$minimum)
            return ['status'=>'waiting_for_'.$minimum.'_orderflow_bars','recorded'=>0,'sent'=>0];
        $rows=$this->record($broker,$orderflow,$this->footprintH1(),false,
            now('Africa/Dar_es_Salaam')->startOfDay()->utc()->timestamp,null);
        $sent=0;
        foreach($rows as $row){
            if(!$row->historical&&$this->notify($row))$sent++;
        }
        return ['status'=>'watching_with_catchup','recorded'=>count($rows),'sent'=>$sent,
            'native_bars'=>count($frames),'bridge_bars'=>count($broker),
            'catchup_seconds'=>(int)config('orderflow.variable_catchup_seconds',86400)];
    }

    private function mergeOrderflow(array $broker,array $native): array
    {
        $merged=[];
        foreach($broker as $bar){
            if(!is_array($bar)||!isset($bar['time'],$bar['open'],$bar['high'],$bar['low'],$bar['close']))continue;
            $volume=(float)($bar['volume']??0);$delta=(float)($bar['delta']??0);
            if(!isset($bar['buy_vol'],$bar['sell_vol'])){
                if($volume<=0)continue;
                $bar['buy_vol']=($volume+$delta)/2;$bar['sell_vol']=($volume-$delta)/2;
            }
            $bar['ask']=(float)$bar['buy_vol'];$bar['bid']=(float)$bar['sell_vol'];
            $bar['volume']=$bar['ask']+$bar['bid'];$bar['delta']=$bar['ask']-$bar['bid'];
            $bar['closed']=(bool)($bar['closed']??true);$bar['source_totals_match']=true;
            $bar['levels']=$bar['levels']??[];$bar['tick_size']=(float)($bar['tick_size']??.1);
            $bar['orderflow_source']='clusterdelta_bridge';$bar['price_source']='mt5_broker';
            $merged[(int)$bar['time']]=$bar;
        }
        foreach($native as $bar){
            if(!is_array($bar)||!isset($bar['time']))continue;
            $bar=app(FootprintService::class)->analysisBar($bar);
            $bar['levels']=$bar['levels']??[];$bar['source_totals_match']=$bar['source_totals_match']??true;
            $bar['orderflow_source']='native_footprint';$bar['price_source']='GC_futures';
            $merged[(int)$bar['time']]=$bar;
        }
        ksort($merged);return array_values($merged);
    }

    private function archivedRange(string $kind,string $timeframe,int $start,int $end): array
    {
        $bars=[];
        for($day=CarbonImmutable::createFromTimestampUTC($start)->startOfDay();$day->timestamp<$end;$day=$day->addDay()){
            foreach($this->replay->archive($kind,$day->format('Y-m-d'),$timeframe) as $bar){
                if(($bar['time']??0)>=$start&&($bar['time']??0)<$end)$bars[(int)$bar['time']]=$bar;
            }
        }
        ksort($bars);return array_values($bars);
    }

    private function footprintH1(): array
    {
        return array_values(array_filter(app(FootprintService::class)->bars('1h',500),
            fn($bar)=>($bar['closed']??false)===true));
    }

    /** Database claim plus delivery log prevents overlapping watcher processes sending twice. */
    public function notify(VariableOpportunity $row,bool $historical=false): bool
    {
        if(!config('orderflow.external_alerts_enabled')||($row->historical&&!$historical))return false;
        $claimed=DB::transaction(function()use($row,$historical){
            $locked=VariableOpportunity::lockForUpdate()->findOrFail($row->id);
            if(AlertLog::where('variable_opportunity_id',$row->id)->where('channel','telegram')->where('status','sent')->exists()){
                $locked->update(['telegram_status'=>'sent']);return false;
            }
            if(!in_array($locked->telegram_status,$historical?['historical','pending','failed']:['pending','failed'],true))return false;
            if($locked->telegram_status==='failed'&&$locked->telegram_attempted_at?->gt(now()->subMinute()))return false;
            if(($locked->evidence['signal_type']??null)!=='delta_extreme'){
                $strict=Setup::where('source',$locked->source)->where('instrument',$locked->instrument)
                    ->where('timeframe','5m')->where('candle_time',$locked->candle_time)->pluck('id');
                if(AlertLog::whereIn('setup_id',$strict)->where('type','NEW_SETUP')->where('channel','telegram')->where('status','sent')->exists()){
                    $locked->update(['telegram_status'=>'covered_by_setup']);return false;
                }
            }
            $locked->update(['telegram_status'=>'sending','telegram_attempted_at'=>now()]);return true;
        });
        if(!$claimed)return false;
        $channels=config('alerts.channels');config(['alerts.channels'=>['telegram']]);
        try{
            $this->alerts->dispatch('VARIABLE_OPPORTUNITY',$this->message($row,$historical),
                strtolower($row->direction),null,$row->id);
        }catch(\Throwable $e){
            $row->update(['telegram_status'=>'failed']);report($e);return false;
        }finally{config(['alerts.channels'=>$channels]);}
        $sent=AlertLog::where('variable_opportunity_id',$row->id)->where('channel','telegram')->where('status','sent')->exists();
        $row->update(['telegram_status'=>$sent?'sent':'failed']);return $sent;
    }

    public function message(VariableOpportunity $row,bool $historical=false): string
    {
        $instrument=htmlspecialchars($row->instrument,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        if ($row->source === 'pepperstone_ctrader') {
            $evidence=$row->evidence??[];
            if(($evidence['signal_type']??null)==='delta_extreme'){
                $finding=htmlspecialchars((string)($evidence['status']??'DELTA EXTREME'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                $delta=(float)($evidence['delta']??0);$ticks=(int)($evidence['tick_count']??0);
                $date=CarbonImmutable::createFromTimestampUTC((int)$row->candle_time)
                    ->setTimezone('Africa/Dar_es_Salaam')->format('d.m.Y H:i EAT');
                $origin=$historical?'Historical cTrader backfill':'Live cTrader feed';
                $price=(float)($evidence['signal_price']??$row->entry);
                return sprintf("<b>Pepperstone XAUUSD · %s</b>\n%s data finding · %s\nSignal price: <b>%.2f</b>\nEstimated delta: <b>%+.0f (%+.1f%%)</b> · %s quote ticks\nThreshold: ±%.1f%%\n<i>Quote-tick estimate, not executed trade volume. This is a data finding, not an entry instruction.</i>",
                    $finding,$origin,$date,$price,$delta,$row->delta_pct,number_format($ticks),
                    (float)($evidence['threshold_pct']??config('orderflow.ctrader_delta_extreme_threshold',10)));
            }
            $label=htmlspecialchars((string)($evidence['status_label']??'Confirmed cTrader signal'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            $reason=htmlspecialchars((string)($evidence['reason']??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            $delta=(float)($evidence['delta']??0);
            return sprintf("<b>%s · %s</b>\n%s · <b>%s</b>\nEntry: <b>%.2f</b> · Stop: <b>%.2f</b>\nDelta estimate: <b>%+.0f (%+.1f%%)</b>\n%s\n<i>Historical Pepperstone reconnect backfill; delta is estimated from quote ticks, not traded volume.</i>",
                $instrument,$historical?'HISTORICAL OPPORTUNITY':'OPPORTUNITY',$label,strtoupper($row->direction),
                $row->entry,$row->stop_loss,$delta,$row->delta_pct,$reason);
        }
        $assessment=$this->messageAssessment($row);
        $delta=(float)($row->evidence['delta']??0);$timeframe=strtoupper($row->timeframe??'5m');
        $heading=$historical?'HISTORICAL OPPORTUNITY':'OPPORTUNITY';
        return sprintf("<b>%s · %s</b>\nTrend: <b>%s</b>\nTimeframe: <b>%s</b>\nDelta: <b>%+.0f (%+.1f%%)</b>\nPrognosis: <b>%s</b>\nSignal: <b>%s</b>",
            $instrument,$heading,$assessment['trend'],$timeframe,$delta,$row->delta_pct,
            $assessment['prognosis'],$assessment['signal']);
    }

    private function messageAssessment(VariableOpportunity $row): array
    {
        $evidence=$row->evidence??[];$candle=$evidence['candle']??[];
        $open=(float)($candle['open']??$row->entry??0);$high=(float)($candle['high']??$open);
        $low=(float)($candle['low']??$open);$close=(float)($candle['close']??$open);
        $delta=(float)($evidence['delta']??0);$deltaDirection=$delta>=0?'BUY':'SELL';
        $trendDirection=($evidence['h1_trend']??'')==='SELL'?'SELL'
            :(($evidence['h1_trend']??'')==='BUY'?'BUY':$row->direction);
        $trend=$trendDirection==='SELL'?'Bearish':'Bullish';
        $relation=$deltaDirection===$trendDirection?'with trend':'against trend';
        $range=$high-$low;$closeLocation=$range>0?($close-$low)/$range:.5;
        $lowerWick=$range>0?(min($open,$close)-$low)/$range:0;
        $upperWick=$range>0?($high-max($open,$close))/$range:0;
        $sequence=$evidence['sequence']??null;

        if($sequence===$row->direction){
            $prognosis='Absorption · '.$relation;$signal=$row->direction;
        }elseif(($delta>0&&$close<$open&&$closeLocation<=.45)||($delta<0&&$close>$open&&$closeLocation>=.55)){
            $prognosis='Absorption · '.$relation;$signal=$delta>0?'SELL':'BUY';
        }elseif(($delta>0&&$lowerWick>=.30&&$closeLocation>=.65)
            ||($delta<0&&$upperWick>=.30&&$closeLocation<=.35)){
            $prognosis='Failed Absorption · '.$relation;$signal=$deltaDirection;
        }elseif(($delta>0&&$closeLocation>=.65)||($delta<0&&$closeLocation<=.35)){
            $prognosis=($delta>0?'Imbalance on High':'Imbalance on Low').' · '.$relation;
            $signal=$deltaDirection;
        }else{
            $prognosis='Continuation · '.$relation;
            $candleDirection=$close>=$open?'BUY':'SELL';
            $signal=$candleDirection===$trendDirection?$trendDirection:$row->direction;
        }
        return ['trend'=>$trend,'prognosis'=>$prognosis,'signal'=>$signal];
    }

    private function fresh(int $received): bool
    {
        return $received<=now()->timestamp+5&&now()->timestamp-$received<60;
    }
}
