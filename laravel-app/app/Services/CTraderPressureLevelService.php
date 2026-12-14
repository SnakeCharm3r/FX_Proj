<?php

namespace App\Services;

class CTraderPressureLevelService
{
    public function __construct(private AbsorptionSequenceService $absorption) {}

    /**
     * Derive pressure-origin M15 zones from completed cTrader bars, then follow
     * each zone with the existing M5 absorption sequence and price acceptance.
     * All cTrader volume values here are classified quote-tick counts.
     */
    public function analyse(array $m5Bars,array $m15Bars,array $h1Bars,int $start,int $end): array
    {
        $now=now()->timestamp;
        $m5=$this->completedBars($m5Bars,300,$now);
        $m15=$this->completedBars($m15Bars,900,$now);
        $h1=$this->completedBars($h1Bars,3600,$now);
        $lookback=max(3,(int)config('orderflow.ctrader_pressure_lookback',12));
        $shiftThreshold=max(0.1,(float)config('orderflow.ctrader_pressure_shift_pp',5));
        $resolutionBars=max(2,(int)config('orderflow.ctrader_pressure_resolution_m5',20));
        $activityRatio=(float)config('orderflow.participation_increased_ratio',1.5);
        $levels=[];

        foreach($m15 as $index=>$bar){
            $time=(int)$bar['time'];
            if($time<$start||$time>=$end||$index<$lookback)continue;
            $volume=$this->volume($bar);if($volume<=0)continue;
            $prior=array_slice($m15,$index-$lookback,$lookback);
            $priorShares=array_map(fn($item)=>$this->deltaShare($item),$prior);
            $priorMedian=$this->median($priorShares);
            $share=$this->deltaShare($bar);
            $shift=100*($share-$priorMedian);
            if(abs($shift)<$shiftThreshold)continue;

            $low=(float)($bar['low']??0);$high=(float)($bar['high']??0);
            if($low<=0||$high<$low)continue;
            $priorVolumes=array_map(fn($item)=>$this->volume($item),array_slice($m15,max(0,$index-20),min(20,$index)));
            $volumeBaseline=$this->median(array_values(array_filter($priorVolumes,fn($value)=>$value>0)));
            $volumeRatio=$volumeBaseline>0?$volume/$volumeBaseline:null;
            $pressure=$bar['delta']>=0?'BUY':'SELL';
            $eventEnd=$time+900;
            $h1Context=$this->h1Context($h1,$eventEnd);
            $level=[
                'id'=>'ctrader-pressure-'.$time,
                'time'=>$time,
                'event_end'=>$eventEnd,
                'zone_low'=>round($low,2),
                'zone_high'=>round($high,2),
                'pressure_direction'=>$pressure,
                'delta'=>(float)$bar['delta'],
                'delta_pct'=>round(100*$share,1),
                'baseline_delta_pct'=>round(100*$priorMedian,1),
                'pressure_shift_pp'=>round($shift,1),
                'tick_count'=>(int)$volume,
                'activity_baseline'=>(int)round($volumeBaseline),
                'activity_ratio'=>$volumeRatio!==null?round($volumeRatio,2):null,
                'activity_increased'=>$volumeRatio!==null&&$volumeRatio>=$activityRatio,
                'h1_context'=>$h1Context['direction'],
                'h1_move'=>$h1Context['move'],
                'h1_aligned'=>$h1Context['direction']==='MIXED'?null:$h1Context['direction']===$pressure,
                'status'=>'PRESSURE_SHIFT',
                'status_label'=>'Pressure shift',
                'status_markers'=>['PL'],
                'result_direction'=>null,
                'resolved_at'=>null,
                'tracker_absorption'=>null,
                'reason'=>'M15 delta share shifted from its rolling baseline; waiting for completed M5 tests.',
            ];

            $after=[];
            foreach($m5 as $m5Index=>$m5Bar){
                $m5Time=(int)$m5Bar['time'];
                if($m5Time<$eventEnd)continue;
                if($m5Time>$eventEnd+$resolutionBars*300)break;
                $after[]=[$m5Index,$m5Bar];
            }
            if(!$after){
                $level['status']='AWAITING_M5_TEST';
                $level['status_label']='Awaiting M5 test';
                $level['reason']='The M15 pressure zone is complete; no later completed M5 test bars are available yet.';
                $levels[]=$level;continue;
            }

            $sequence=null;
            foreach($after as [$m5Index,$m5Bar]){
                $window=array_slice($m5,max(0,$m5Index-39),min(40,$m5Index+1));
                $evidence=$this->absorption->analyse($window,'5m');
                if(!($evidence['qualified']??false))continue;
                $expectedDirection=$pressure==='SELL'?'BUY':'SELL';
                $effortTime=(int)($evidence['effort_time']??0);
                $effortLow=(float)($evidence['effort_low']??0);$effortHigh=(float)($evidence['effort_high']??0);
                if(($evidence['direction']??null)!==$expectedDirection
                    ||$effortTime<$eventEnd||$effortTime>$eventEnd+2*300
                    ||(int)($evidence['confirmation_time']??PHP_INT_MAX)>$eventEnd+8*300
                    ||$effortHigh<$low||$effortLow>$high)continue;
                $sequence=$evidence;break;
            }

            $alignedStreak=0;$reversalStreak=0;$continuationAt=null;$reversalAt=null;$previousTestTime=null;
            $reactionCandidate=false;
            foreach($after as [$m5Index,$test]){
                $testTime=(int)$test['time'];$testDelta=(float)$test['delta'];$close=(float)$test['close'];
                if($previousTestTime!==null&&$testTime-$previousTestTime>600){$alignedStreak=0;$reversalStreak=0;}
                $previousTestTime=$testTime;
                $outsideWithPressure=$pressure==='SELL'
                    ?$close<$low&&$testDelta<0
                    :$close>$high&&$testDelta>0;
                $alignedStreak=$outsideWithPressure?$alignedStreak+1:0;
                if($alignedStreak>=2){$continuationAt=$testTime;break;}

                if($sequence&&$testTime>(int)($sequence['confirmation_time']??0)){
                    $outsideAgainstPressure=$pressure==='SELL'
                        ?$close>$high&&$testDelta>0
                        :$close<$low&&$testDelta<0;
                    $reversalStreak=$outsideAgainstPressure?$reversalStreak+1:0;
                    if($reversalStreak>=2){$reversalAt=$testTime;break;}
                }

                if($testTime<=$eventEnd+3*300){
                    $range=max(0.000001,(float)$test['high']-(float)$test['low']);
                    $closeLocation=($close-(float)$test['low'])/$range;
                    $tolerance=max(0.1,($high-$low)*0.15);
                    $reactionCandidate=$reactionCandidate||($pressure==='SELL'
                        ?$testDelta<0&&(float)$test['low']<=$low+$tolerance&&$close>$low&&$closeLocation>=0.55
                        :$testDelta>0&&(float)$test['high']>=$high-$tolerance&&$close<$high&&$closeLocation<=0.45);
                }
            }

            $level['tracker_absorption']=$sequence;
            if($sequence&&$continuationAt!==null&&(int)($sequence['confirmation_time']??PHP_INT_MAX)<=$continuationAt){
                $level['status']='FAILED_ABSORPTION_CONTINUATION';
                $level['status_label']='Absorption failed · continuation';
                $level['result_direction']=$pressure;
                $level['resolved_at']=$continuationAt;
                $level['reason']='The existing M5 absorption sequence qualified, then two M5 closes accepted beyond the pressure zone with the original pressure.';
            }elseif($sequence&&$reversalAt!==null){
                $level['status']='REVERSAL_CONFIRMED';
                $level['status_label']='Reversal confirmed';
                $level['result_direction']=$pressure==='SELL'?'BUY':'SELL';
                $level['resolved_at']=$reversalAt;
                $level['reason']='The existing M5 absorption sequence qualified and price held beyond the opposite edge of the M15 pressure zone.';
            }elseif($sequence){
                $level['status']='ABSORPTION_SEQUENCE';
                $level['status_label']='M5 absorption sequence';
                $level['result_direction']=$sequence['direction'];
                $level['resolved_at']=(int)($sequence['confirmation_time']??0)?:null;
                $level['reason']=$sequence['reason']??'The existing M5 absorption sequence qualified inside the pressure zone.';
            }elseif($continuationAt!==null){
                $level['status']='CONTINUATION_CONFIRMED';
                $level['status_label']='Continuation confirmed';
                $level['result_direction']=$pressure;
                $level['resolved_at']=$continuationAt;
                $level['reason']='Two completed M5 closes accepted beyond the pressure zone with delta aligned to the M15 pressure.';
            }elseif($reactionCandidate){
                $level['status']='ABSORPTION_CANDIDATE';
                $level['status_label']='Absorption candidate';
                $level['result_direction']=$pressure==='SELL'?'BUY':'SELL';
                $level['reason']='M5 pressure tested the zone and price rejected the pressure-side edge, but the existing tracker confirmation is incomplete.';
            }else{
                $level['status']='PRESSURE_SHIFT';
                $level['status_label']='Pressure shift';
            }
            $level['status_markers']=match($level['status']){
                'FAILED_ABSORPTION_CONTINUATION'=>['ABS','CONT'],
                'REVERSAL_CONFIRMED'=>['ABS','REV'],
                'ABSORPTION_CANDIDATE','ABSORPTION_SEQUENCE'=>['ABS'],
                'CONTINUATION_CONFIRMED'=>$reactionCandidate?['ABS','CONT']:['CONT'],
                default=>['PL'],
            };
            $levels[]=$level;
        }
        return $levels;
    }

    private function completedBars(array $bars,int $period,int $now): array
    {
        $rows=[];
        foreach($bars as $bar){
            if(!is_array($bar)||!isset($bar['time'],$bar['open'],$bar['high'],$bar['low'],$bar['close']))continue;
            if((int)$bar['time']+$period>$now)continue;
            $volume=$this->volume($bar);$delta=(float)($bar['delta']??0);
            if(!isset($bar['buy_vol'],$bar['sell_vol'])){
                $bar['buy_vol']=max(0,($volume+$delta)/2);
                $bar['sell_vol']=max(0,($volume-$delta)/2);
            }
            $bar['volume']=$volume;$bar['delta']=$delta;$bar['closed']=true;
            $rows[]=$bar;
        }
        usort($rows,fn($a,$b)=>(int)$a['time']<=>(int)$b['time']);
        return $rows;
    }

    private function volume(array $bar): float
    {
        if(isset($bar['buy_vol'],$bar['sell_vol']))return (float)$bar['buy_vol']+(float)$bar['sell_vol'];
        return (float)($bar['volume']??0);
    }

    private function deltaShare(array $bar): float
    {
        $volume=$this->volume($bar);
        return $volume>0?(float)($bar['delta']??0)/$volume:0.0;
    }

    private function h1Context(array $h1,int $eventEnd): array
    {
        $completed=array_values(array_filter($h1,fn($bar)=>(int)$bar['time']+3600<=$eventEnd));
        $window=array_slice($completed,-3);
        if(count($window)<2)return ['direction'=>'UNAVAILABLE','move'=>null];
        $move=(float)end($window)['close']-(float)$window[0]['open'];
        $travel=array_sum(array_map(fn($bar)=>abs((float)$bar['close']-(float)$bar['open']),$window));
        $efficiency=$travel>0?abs($move)/$travel:0;
        $direction=$efficiency<0.35?'MIXED':($move>=0?'BUY':'SELL');
        return ['direction'=>$direction,'move'=>round($move,2)];
    }

    private function median(array $values): float
    {
        $values=array_values(array_filter($values,fn($value)=>is_numeric($value)));
        if(!$values)return 0.0;
        sort($values,SORT_NUMERIC);$middle=intdiv(count($values),2);
        return count($values)%2?(float)$values[$middle]:((float)$values[$middle-1]+(float)$values[$middle])/2;
    }
}
