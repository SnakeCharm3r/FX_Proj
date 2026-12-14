@extends('layouts.app')
@section('title','Opportunity Chart')
@push('styles')
<style>
#op-chart{height:620px;position:relative}.op-session-overlay{position:absolute;inset:0;width:100%;height:100%;pointer-events:none;z-index:5}.op-layout{display:grid;grid-template-columns:minmax(0,1fr) 350px;gap:16px}.op-list{max-height:430px;overflow:auto}.op-button{width:100%;text-align:left;border:0;border-left:3px solid transparent;border-bottom:1px solid var(--bg-border);background:transparent;color:#e2e8f0;padding:12px}.op-button.selected{background:rgba(245,200,66,.07);border-left-color:var(--gold)}.op-values{display:grid;grid-template-columns:1fr 1fr;gap:8px}.op-values .label{font-size:.65rem;color:var(--text-muted-custom)}.op-values .value{font-family:'JetBrains Mono',monospace}.op-copy{font-size:.75rem;color:var(--text-muted-custom)}@media(max-width:1100px){.op-layout{grid-template-columns:minmax(0,1fr)}#op-chart{height:480px}}
</style>
@endpush
@section('content')
<div class="d-flex justify-content-between flex-wrap gap-3 mb-3">
    <div><h5 class="mb-1">Gold order-flow opportunities</h5><div class="op-copy">Gold price and order-flow chart · select the price and delta feeds independently</div></div>
    <div class="d-flex gap-2 align-items-center flex-wrap">
        <form id="op-date-form" class="d-flex gap-2 align-items-center flex-wrap"><label class="small" for="op-date">End date</label><input type="date" id="op-date" class="form-control form-control-sm" value="{{ request('date',now('Africa/Dar_es_Salaam')->format('Y-m-d')) }}"><select id="op-days" class="form-select form-select-sm"><option value="1" @selected(request('days')==='1')>1 day</option><option value="3" @selected(request('days')==='3')>3 days</option><option value="7" @selected(!in_array(request('days'),['1','3'],true))>7 days</option></select><select id="op-timeframe" class="form-select form-select-sm"><option value="5m" @selected(request('tf','5m')==='5m')>M5</option><option value="15m" @selected(request('tf')==='15m')>M15</option><option value="1h" @selected(request('tf')==='1h')>H1</option></select><button class="btn btn-sm btn-warning">View</button></form>
        <button type="button" class="btn btn-sm btn-outline-warning" id="op-ctrader-refresh"><i class="bi bi-arrow-repeat me-1"></i>Restart feed services</button>
    </div>
</div>
<div id="op-status" class="op-copy mb-2" role="status">Loading the seven-day Pepperstone chart window…</div>
<div id="op-ctrader-refresh-status" class="op-copy mb-2" role="status" aria-live="polite"></div>
<div id="op-coverage" class="op-copy mb-2"></div>
<div class="d-flex flex-wrap gap-3 mb-3">
    <label class="small">Chart prices <select id="op-price-source" class="form-select form-select-sm"><option value="ctrader_xauusd" selected>Pepperstone cTrader XAUUSD · live</option><option value="mt5_broker">MT5 XAUUSD</option><option value="GC_futures">GC futures · native footprint coverage</option></select></label>
    <label class="small">Delta overlay <select id="op-delta-source" class="form-select form-select-sm"><option value="ctrader_estimate" selected>Pepperstone estimated tick delta</option><option value="clusterdelta_gc">ClusterDelta GC traded-volume delta</option></select></label>
</div>
<div class="d-flex flex-wrap gap-3 mb-3 small">
    <label style="color:var(--green-bull)"><input id="op-buy" type="checkbox" checked> BUY</label><label style="color:var(--red-bear)"><input id="op-sell" type="checkbox" checked> SELL</label>
    @foreach([25,50,75,100] as $score)<label><input class="op-tier" type="checkbox" value="{{ $score }}" checked> {{ $score }}% rules</label>@endforeach
    <button type="button" class="btn btn-sm btn-outline-secondary py-0" id="op-reset">Show full week</button>
</div>
<div class="op-layout">
    <div>
        <div class="card-panel mb-3"><div class="card-header-custom"><span id="op-chart-title">Pepperstone XAUUSD + estimated tick delta</span><span id="op-period">EAT</span></div><div id="op-chart"></div><div class="px-3 pt-2 op-copy" id="op-delta-check">Delta check: waiting for data</div><div class="p-3 op-copy" id="op-chart-basis">Delta extremes use the opportunity chart's normalized ±10% delta check: positive extremes are marked overbought and negative extremes oversold. cTrader tick delta remains an estimate, not executed trade volume.</div></div>
        <div class="card-panel p-3"><div class="small fw-semibold mb-2">Chart signals</div><div class="op-copy">Probable 25%: delta is at least ±10% of volume and total volume is at least 1.5× its rolling median. Probable 75%: a completed M5 absorption sequence. These chart probabilities are read-only and are not sent to Telegram. Saved candidates retain the live strategy's 25 / 50 / 75 / 100% score.</div></div>
    </div>
    <aside class="card-panel"><div class="card-header-custom"><span>Signals in view</span><span id="op-count">0</span></div><div class="op-list" id="op-list"></div>
        <div class="p-3" style="border-top:1px solid var(--bg-border)"><div id="op-title" class="fw-semibold mb-2">Select a marker</div><div id="op-selected-time" class="op-copy mb-3"></div><div class="op-values" id="op-values"></div><div class="op-copy mt-3" id="op-reason"></div><div class="op-copy mt-2" id="op-support"></div><div class="op-copy mt-2" id="op-risk"></div><div class="op-copy mt-2" id="op-delivery"></div></div>
    </aside>
</div>
@endsection
@push('scripts')
<script src="https://unpkg.com/lightweight-charts@4.2.0/dist/lightweight-charts.standalone.production.js"></script>
<script>
(() => {
    const host=document.getElementById('op-chart'),eat=value=>new Date((Number(value)+10800)*1000).toISOString().slice(5,16).replace('T',' ');
    const eatDate=value=>new Date((Number(value)+10800)*1000).toISOString().slice(0,10).split('-').reverse().join('.');
    const chart=LightweightCharts.createChart(host,{height:host.clientHeight,layout:{background:{color:'#141720'},textColor:'#8d97b0'},grid:{vertLines:{color:'#252a38'},horzLines:{color:'#252a38'}},rightPriceScale:{scaleMargins:{top:.05,bottom:.30}},timeScale:{timeVisible:true,tickMarkFormatter:(time,tickMarkType)=>tickMarkType===2?eatDate(time):eat(time).slice(-5)},localization:{timeFormatter:time=>eat(time)+' EAT'}});
    const sessionCanvas=document.createElement('canvas');sessionCanvas.className='op-session-overlay';host.appendChild(sessionCanvas);const sessionContext=sessionCanvas.getContext('2d');
    const series=chart.addCandlestickSeries({upColor:'#00c076',downColor:'#ff3b5c',borderVisible:false,wickUpColor:'#00c076',wickDownColor:'#ff3b5c'});
    const volumeSeries=chart.addHistogramSeries({priceScaleId:'volume',priceFormat:{type:'volume'},lastValueVisible:false,priceLineVisible:false});
    chart.priceScale('volume').applyOptions({scaleMargins:{top:.76,bottom:0},borderVisible:false});
    let report=null,selected=null,selectedPressure=null,busy=false,first=true,lines=[];
    const sessionSpecs=[{label:'LND',hour:8,minute:0,zone:'Europe/London',color:'#63a7ff'},{label:'NYSE',hour:9,minute:30,zone:'America/New_York',color:'#f5c842'},{label:'TKY',hour:9,minute:0,zone:'Asia/Tokyo',color:'#c792ea'}];
    function localSessionEpoch(date,hour,minute,zone){
        const [year,month,day]=date.split('-').map(Number);let stamp=Date.UTC(year,month-1,day,hour,minute);
        const formatter=new Intl.DateTimeFormat('en-GB',{timeZone:zone,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'});
        for(let i=0;i<2;i++){const parts=Object.fromEntries(formatter.formatToParts(new Date(stamp)).map(part=>[part.type,part.value]));const represented=Date.UTC(+parts.year,+parts.month-1,+parts.day,+parts.hour,+parts.minute,+parts.second);stamp+=Date.UTC(year,month-1,day,hour,minute)-represented;}
        return Math.floor(stamp/1000);
    }
    function drawSessionLines(){
        const ratio=window.devicePixelRatio||1,width=host.clientWidth,height=host.clientHeight;sessionCanvas.width=Math.round(width*ratio);sessionCanvas.height=Math.round(height*ratio);sessionCanvas.style.width=width+'px';sessionCanvas.style.height=height+'px';sessionContext.setTransform(ratio,0,0,ratio,0,0);sessionContext.clearRect(0,0,width,height);if(!report)return;
        const start=Number(report.period_start),end=Number(report.period_end),firstDate=new Date((start+10800)*1000).toISOString().slice(0,10),lastDate=new Date((end+10800)*1000).toISOString().slice(0,10);
        for(let day=new Date(firstDate+'T00:00:00Z');day<=new Date(lastDate+'T00:00:00Z');day.setUTCDate(day.getUTCDate()+1)){const date=day.toISOString().slice(0,10);for(const session of sessionSpecs){const time=localSessionEpoch(date,session.hour,session.minute,session.zone);if(time<start||time>=end)continue;const x=chart.timeScale().timeToCoordinate(time);if(x==null||x<0||x>width)continue;sessionContext.save();sessionContext.strokeStyle=session.color+'99';sessionContext.lineWidth=1;sessionContext.setLineDash([4,4]);sessionContext.beginPath();sessionContext.moveTo(x,22);sessionContext.lineTo(x,height-24);sessionContext.stroke();sessionContext.setLineDash([]);sessionContext.font='600 11px system-ui';const labelWidth=sessionContext.measureText(session.label).width+12;sessionContext.fillStyle='#141720';sessionContext.fillRect(x-labelWidth/2,4,labelWidth,17);sessionContext.fillStyle=session.color;sessionContext.textAlign='center';sessionContext.fillText(session.label,x,16);sessionContext.restore();}}
    }
    const fmt=(value,digits=2)=>value==null?'—':Number(value).toLocaleString(undefined,{minimumFractionDigits:digits,maximumFractionDigits:digits});
    const put=(id,value)=>document.getElementById(id).textContent=value;
    const pressureStages=level=>Array.isArray(level.status_markers)&&level.status_markers.length?level.status_markers:(level.status==='FAILED_ABSORPTION_CONTINUATION'?['ABS','CONT']:(level.status==='REVERSAL_CONFIRMED'?['ABS','REV']:(level.status==='ABSORPTION_CANDIDATE'||level.status==='ABSORPTION_SEQUENCE'?['ABS']:(level.status.includes('CONTINUATION')?['CONT']:['PL']))));
    const combined=()=>[...(report?.opportunities||[]).map(row=>({...row,marker_type:'saved'})),...(report?.probable_setups||[]).map(row=>({...row,marker_type:'probable'}))];
    const visible=()=>{const tiers=[...document.querySelectorAll('.op-tier:checked')].map(node=>Number(node.value));return combined().filter(row=>(row.evidence?.signal_type==='delta_extreme'||tiers.includes(Number(row.score)))&&document.getElementById(row.direction==='BUY'?'op-buy':'op-sell').checked);};
    function clearDetails(){selected=null;selectedPressure=null;put('op-title','Select a marker');for(const id of ['op-selected-time','op-reason','op-support','op-risk','op-delivery'])put(id,'');document.getElementById('op-values').replaceChildren();for(const line of lines)series.removePriceLine(line);lines=[];}
    function addValue(grid,label,value){const box=document.createElement('div'),name=document.createElement('div'),data=document.createElement('div');name.className='label';name.textContent=label;data.className='value';data.textContent=value;box.append(name,data);grid.appendChild(box);}
    function focus(id,scroll=false){
        selected=String(id);selectedPressure=null;const row=combined().find(item=>String(item.id)===selected);if(!row)return;
        document.querySelectorAll('.op-button').forEach(button=>button.classList.toggle('selected',button.dataset.id===selected));
        const probable=row.marker_type==='probable',deltaFinding=row.evidence?.signal_type==='delta_extreme';put('op-title',deltaFinding?row.evidence.status+' · Δ'+(row.delta_pct>0?'+':'')+fmt(row.delta_pct,1)+'%':(probable?'Probable ':'Saved ')+row.direction+' · '+row.score+'% rules');document.getElementById('op-title').style.color=row.direction==='BUY'?'var(--green-bull)':'var(--red-bear)';
        put('op-selected-time',eat(row.candle_time)+' EAT · '+(probable?'historical filter match':(row.historical?'historical saved candidate':'live saved candidate')));
        const grid=document.getElementById('op-values');grid.replaceChildren();
        if(probable){
            for(const [label,value] of [['Delta',fmt(row.delta,0)+' / '+(row.delta_pct>0?'+':'')+fmt(row.delta_pct,1)+'%'],['Total volume',fmt(row.volume,0)],['Volume / normal',fmt(row.volume_ratio,2)+'×'],['Participation',row.participation],['Sequence',row.sequence||'None'],['Delta source',row.source.replaceAll('_',' ')]])addValue(grid,label,value);
            put('op-reason',row.reason);put('op-support','This marker was reconstructed from the selected historical window using the current delta and participation filters.');put('op-risk','Probable markers do not create entry, stop or target levels.');put('op-delivery','Telegram: not sent · chart analysis only');
        }else if(deltaFinding){
            for(const [label,value] of [['Signal price',fmt(row.evidence.signal_price) ],['Estimated delta',fmt(row.evidence.delta,0)+' / '+(row.delta_pct>0?'+':'')+fmt(row.delta_pct,1)+'%'],['Quote ticks',fmt(row.evidence.tick_count,0)],['Threshold','±'+fmt(row.evidence.threshold_pct,1)+'%'],['Finding',row.evidence.status],['Source','Pepperstone cTrader']])addValue(grid,label,value);
            put('op-reason',row.evidence.reason);put('op-support','Delta is estimated from quote-tick direction counts; it is not executed trade volume.');put('op-risk','Data finding only · direction is context, not an entry instruction.');put('op-delivery','Telegram: '+String(row.telegram_status).replaceAll('_',' '));
            for(const line of lines)series.removePriceLine(line);lines=[];if(report.price_source==='ctrader_xauusd')lines.push(series.createPriceLine({price:Number(row.evidence.signal_price),color:row.direction==='BUY'?'#00c076':'#ff3b5c',lineWidth:1,lineStyle:2,axisLabelVisible:true,title:'Signal price'}));
        }else{
            const native=row.evidence?.price_source==='GC_futures',ctrader=row.source==='pepperstone_ctrader',prefix=native?'GC ':(ctrader?'XAUUSD ':'MT5 ');
            const flowTotal=ctrader?row.evidence?.tick_count:row.evidence?.volume;
            const flowLabel=ctrader?'Quote ticks':'Total volume';
            for(const [label,value] of [[prefix+'Entry',fmt(row.entry)],[prefix+'SL',fmt(row.stop_loss)],[prefix+'TP1',fmt(row.tp1)],[prefix+'TP2',fmt(row.tp2)],['Delta',fmt(row.evidence?.delta,0)+' / '+(row.delta_pct>0?'+':'')+fmt(row.delta_pct,1)+'%'],[flowLabel,fmt(flowTotal,0)],['Volume / normal',ctrader?'—':fmt(row.evidence?.volume_ratio,2)+'×'],['H1 trend',row.evidence?.h1_trend||row.evidence?.h1_context||'—'],['Signal type',row.evidence?.status_label||row.evidence?.finding||'Saved opportunity'],['CVD',ctrader?'—':fmt(row.evidence?.cvd,0)]])addValue(grid,label,value);
            put('op-reason',row.evidence?.reason||row.evidence?.finding||'Saved opportunity');put('op-support',ctrader?'Recalculated from Pepperstone cTrader historical quote bars. Delta and quote counts are estimates, not traded volume.':'Saved '+(row.historical?'historical':'live')+' opportunity using '+(row.evidence?.footprint_status||'GC order flow')+'.');put('op-risk','Stop distance '+fmt(row.risk_points)+' points · strict entry approval remains separate.');put('op-delivery','Telegram: '+String(row.telegram_status).replaceAll('_',' '));
            for(const line of lines)series.removePriceLine(line);lines=[];if((native?'GC_futures':(ctrader?'ctrader_xauusd':'mt5_broker'))===report.price_source)for(const [title,price,color] of [['Entry',row.entry,'#f5c842'],['SL',row.stop_loss,'#ff3b5c'],['TP1',row.tp1,'#00c076'],['TP2',row.tp2,'#48c6ac']])lines.push(series.createPriceLine({price,color,lineWidth:1,lineStyle:2,axisLabelVisible:true,title}));
        }
        if(probable){for(const line of lines)series.removePriceLine(line);lines=[];}if(scroll)chart.timeScale().setVisibleRange({from:row.candle_time-24*({"5m":300,"15m":900,"1h":3600}[report.timeframe]),to:row.candle_time+24*({"5m":300,"15m":900,"1h":3600}[report.timeframe])});
    }
    function focusPressure(level,scroll=false){
        selected=null;selectedPressure=level.id;for(const line of lines)series.removePriceLine(line);lines=[];
        const stages=pressureStages(level);put('op-title',stages.join('|')+' · M15 pressure event');
        document.getElementById('op-title').style.color=level.status.includes('CONTINUATION')?'#f5c842':(level.result_direction==='BUY'?'var(--green-bull)':(level.result_direction==='SELL'?'var(--red-bear)':'#aab4c8'));
        put('op-selected-time',eat(level.time)+' EAT · completed M15 pressure shift');
        const grid=document.getElementById('op-values');grid.replaceChildren();
        for(const [label,value] of [
            ['M15 zone',fmt(level.zone_low)+' – '+fmt(level.zone_high)],
            ['Pressure',level.pressure_direction+' · Δ'+(level.delta>0?'+':'')+fmt(level.delta,0)+' / '+fmt(level.delta_pct,1)+'%'],
            ['Pressure shift',(level.pressure_shift_pp>0?'+':'')+fmt(level.pressure_shift_pp,1)+'% · prior median '+fmt(level.baseline_delta_pct,1)+'%'],
            ['M15 activity',fmt(level.activity_ratio,2)+'× same-timeframe median · '+(level.activity_increased?'increased':'not increased')],
            ['Prior H1',level.h1_context+(level.h1_move==null?'':' · '+(level.h1_move>0?'+':'')+fmt(level.h1_move))],
            ['Observed stages',stages.join('|')],
            ['Latest status',level.status_label]
        ])addValue(grid,label,value);
        put('op-reason',level.reason);
        put('op-support',stages.includes('ABS')&&stages.includes('CONT')?'One M15 pressure event: ABS marks the earlier absorption test; CONT marks the later two-close continuation confirmation. ABS can be a candidate without a confirmed tracker sequence.':(level.tracker_absorption?.reason||'The existing M5 tracker sequence did not confirm absorption for this pressure zone.'));
        put('op-risk','Research annotation only · cTrader delta is estimated from quote ticks, not executed trade volume.');
        put('op-delivery','Not stored as a trade opportunity or sent to Telegram.');
        const zoneColor=level.result_direction==='BUY'?'#00c076':(level.result_direction==='SELL'?'#ff3b5c':'#aab4c8');
        lines.push(series.createPriceLine({price:Number(level.zone_low),color:zoneColor,lineWidth:1,lineStyle:2,axisLabelVisible:true,title:'M15 zone low'}));
        lines.push(series.createPriceLine({price:Number(level.zone_high),color:zoneColor,lineWidth:1,lineStyle:2,axisLabelVisible:true,title:'M15 zone high'}));
        if(scroll){const period={"5m":300,"15m":900,"1h":3600}[report.timeframe]||300;chart.timeScale().setVisibleRange({from:level.time-6*period,to:(level.resolved_at||level.event_end)+6*period});}
    }
    function render(){
        const rows=visible(),list=document.getElementById('op-list');list.replaceChildren();
        for(const row of rows.slice().reverse()){const button=document.createElement('button');button.type='button';button.className='op-button';button.dataset.id=String(row.id);const title=document.createElement('div');title.textContent=row.evidence?.signal_type==='delta_extreme'?row.evidence.status+' · Δ'+(row.delta_pct>0?'+':'')+fmt(row.delta_pct,1)+'%':(row.marker_type==='probable'?'Probable ':'Saved ')+row.direction+' '+row.score+'% · Δ'+(row.delta_pct>0?'+':'')+fmt(row.delta_pct,1)+'%';title.style.color=row.direction==='BUY'?'var(--green-bull)':'var(--red-bear)';const subtitle=document.createElement('div');subtitle.className='op-copy';const ratio=row.marker_type==='probable'?row.volume_ratio:row.evidence?.volume_ratio;const volumeLabel=row.source==='pepperstone_ctrader'?fmt(row.evidence?.tick_count,0)+' quote ticks':fmt(ratio,2)+'× volume';subtitle.textContent=eat(row.candle_time)+' EAT · '+volumeLabel;button.append(title,subtitle);button.addEventListener('click',()=>focus(row.id,true));list.appendChild(button);}
        put('op-count',rows.length);if(!rows.length){const message=document.createElement('p');message.className='p-3 op-copy';message.textContent='No saved or probable signals match these filters.';list.appendChild(message);}
        const candleTimes=new Set((report?.candles||[]).map(candle=>candle.time));
        const signalMarkers=rows.filter(row=>candleTimes.has(row.candle_time)).map(row=>({id:String(row.id),time:row.candle_time,position:row.direction==='BUY'?'belowBar':'aboveBar',color:row.direction==='BUY'?'#00c076':'#ff3b5c',shape:row.marker_type==='probable'?'circle':(row.direction==='BUY'?'arrowUp':'arrowDown'),text:row.evidence?.signal_type==='delta_extreme'?(row.evidence.status==='OVERBOUGHT'?'OB ':'OS ')+(row.delta_pct>0?'+':'')+fmt(row.delta_pct,1)+'%':(row.marker_type==='probable'?'P':'S')+row.score+' Δ'+(row.delta_pct>0?'+':'')+fmt(row.delta_pct,1)+'%'}));
        const savedExtremeTimes=new Set(rows.filter(row=>row.evidence?.signal_type==='delta_extreme').map(row=>row.candle_time));
        const threshold=Number(report?.ctrader_delta_extreme_threshold??10);
        const deltaMarkers=(report?.delta||[]).filter(point=>candleTimes.has(point.time)&&!savedExtremeTimes.has(point.time)&&(point.delta_pct>=threshold||point.delta_pct<=-threshold)).map(point=>({
            time:point.time,position:point.delta_pct>=threshold?'aboveBar':'belowBar',
            color:point.delta_pct>=threshold?'#ff3b5c':'#00c076',shape:point.delta_pct>=threshold?'arrowDown':'arrowUp',
            text:(point.delta_pct>=threshold?'OB ':'OS ')+(point.delta_pct>0?'+':'')+fmt(point.delta_pct,1)+'%'
        }));
        const period={"5m":300,"15m":900,"1h":3600}[report?.timeframe]||300;
        const pressureLevels=report?.pressure_levels||[];
        const pressureMarkers=pressureLevels.map(level=>{
            const time=Math.floor(Number(level.time)/period)*period;
            if(!candleTimes.has(time))return null;
            const confirmed=level.status==='REVERSAL_CONFIRMED',continuation=level.status.includes('CONTINUATION');
            const absorption=level.status==='ABSORPTION_CANDIDATE'||level.status==='ABSORPTION_SEQUENCE'||level.status==='FAILED_ABSORPTION_CONTINUATION';
            const direction=confirmed?level.result_direction:level.pressure_direction;
            return {time,position:direction==='BUY'?'belowBar':'aboveBar',
                color:confirmed?(direction==='BUY'?'#00c076':'#ff3b5c'):(continuation||absorption?'#f5c842':'#8b9bb5'),
                shape:confirmed?(direction==='BUY'?'arrowUp':'arrowDown'):(continuation||absorption?'circle':'square'),
                text:pressureStages(level).join('|')+' '+(level.pressure_shift_pp>0?'+':'')+fmt(level.pressure_shift_pp,1)+'%'};
        }).filter(Boolean);
        series.setMarkers([...signalMarkers,...deltaMarkers,...pressureMarkers].sort((a,b)=>a.time-b.time));
        if(selectedPressure){const level=pressureLevels.find(item=>item.id===selectedPressure);if(level)focusPressure(level);else clearDetails();}
        else if(rows.length){if(!rows.some(row=>String(row.id)===selected))selected=String(rows[rows.length-1].id);focus(selected);}else clearDetails();
    }
    async function refresh(){
        if(busy)return;busy=true;const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),30000);
        try{const source=document.getElementById('op-price-source').value,deltaSource=document.getElementById('op-delta-source').value,params=new URLSearchParams({date:document.getElementById('op-date').value,days:document.getElementById('op-days').value,tf:document.getElementById('op-timeframe').value,price_source:source,delta_source:deltaSource});const response=await fetch('/api/variable-opportunities?'+params,{cache:'no-store',signal:controller.signal});if(!response.ok)throw Error('Unavailable');report=await response.json();series.setData(report.candles);const candleByTime=new Map(report.candles.map(candle=>[candle.time,candle]));volumeSeries.setData(report.delta.map(point=>({time:point.time,value:point.volume,color:(candleByTime.get(point.time)?.close??0)>=(candleByTime.get(point.time)?.open??0)?'rgba(0,192,118,.55)':'rgba(255,59,92,.55)'})));render();drawSessionLines();
            const threshold=Number(report.ctrader_delta_extreme_threshold??10),overbought=(report.delta||[]).filter(point=>point.delta_pct>=threshold),oversold=(report.delta||[]).filter(point=>point.delta_pct<=-threshold);
            const latestDelta=(report.delta||[]).slice(-1)[0];
            put('op-delta-check','Delta extremes (±'+fmt(threshold,1)+'% of quote ticks): '+overbought.length+' overbought · '+oversold.length+' oversold'+(latestDelta?' · latest '+(latestDelta.delta_pct>=threshold?'OVERBOUGHT':(latestDelta.delta_pct<=-threshold?'OVERSOLD':'NEUTRAL'))+' ('+(latestDelta.delta_pct>0?'+':'')+fmt(latestDelta.delta_pct,1)+'%)':' · no delta bars'));
            const priceName={ctrader_xauusd:'Pepperstone XAUUSD',mt5_broker:'MT5 XAUUSD',GC_futures:'GC futures'}[report.price_source]||report.price_source;
            const deltaName=report.delta_source==='ctrader_estimate'?'Pepperstone estimated tick delta':'ClusterDelta GC traded-volume delta';
            put('op-chart-title',priceName+' + '+deltaName+' · '+report.timeframe.toUpperCase());
            put('op-chart-basis',(report.delta_source==='ctrader_estimate'?'Volume columns show classified cTrader quote-tick counts, colored by candle direction.':'Volume columns show the selected order-flow volume, colored by candle direction.')+' OB/OS markers use delta share ≥ +'+fmt(report.ctrader_delta_extreme_threshold??10,1)+'% / ≤ −'+fmt(report.ctrader_delta_extreme_threshold??10,1)+'%.'+(report.delta_source==='ctrader_estimate'?' cTrader delta is estimated from quote ticks, not executed trade volume.':' ClusterDelta delta is traded-volume delta.'));
            put('op-period',eat(report.period_start)+'–'+eat(report.period_end)+' EAT');
            const feedState=report.connection_connected?(report.backfill_state==='running'?'backfilling':(report.feed_fresh?'live quote':'connected · no recent quote')):(report.connection_state==='stale'?'reconnecting':'offline');
            put('op-status',report.summary.total+' saved · '+report.summary.probable+' probable ('+report.summary.probable_buy+' BUY / '+report.summary.probable_sell+' SELL) · '+deltaName+' · '+feedState);
            const coverage=report.coverage,pressure=report.pressure_levels||[],sequences=pressure.filter(level=>['ABSORPTION_SEQUENCE','REVERSAL_CONFIRMED','FAILED_ABSORPTION_CONTINUATION'].includes(level.status)).length,confirmed=pressure.filter(level=>level.status==='REVERSAL_CONFIRMED').length,continued=pressure.filter(level=>level.status.includes('CONTINUATION')).length;put('op-coverage',coverage.chart_bars+' candles · '+coverage.delta_bars+' selected delta bars ('+coverage.footprint_bars+' native footprint, '+coverage.bridge_delta_bars+' GC bridge, '+coverage.ctrader_bars+' cTrader bars)'+(report.delta_source==='ctrader_estimate'?' · '+pressure.length+' M15 pressure zones ('+sequences+' tracker sequences, '+confirmed+' reversals, '+continued+' continuations)':'' )+'.');if(first&&report.candles.length){chart.timeScale().fitContent();first=false;}
        }catch(error){put('op-status','Cannot refresh the opportunity window. Retrying in 10 seconds.');}finally{clearTimeout(timer);busy=false;}
    }
    document.getElementById('op-ctrader-refresh').addEventListener('click',async()=>{
        const button=document.getElementById('op-ctrader-refresh'),status=document.getElementById('op-ctrader-refresh-status');
        button.disabled=true;status.textContent='Restarting cTrader and requesting a seven-day backfill…';
        try{
            const response=await fetch('{{ route('ctrader.refresh') }}',{method:'POST',headers:{'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content,'Accept':'application/json'}});
            const result=await response.json();
            if(!response.ok)throw new Error(result.message||'Restart failed');
            status.textContent=result.message+' The chart will update as data arrives.';
            setTimeout(()=>{first=true;refresh();},5000);
        }catch(error){status.textContent=error.message||'Could not restart the cTrader feed.';}
        finally{setTimeout(()=>{button.disabled=false;},15000);}
    });
    chart.timeScale().subscribeVisibleTimeRangeChange(drawSessionLines);chart.subscribeClick(point=>{if(!point.time)return;const row=visible().find(item=>item.candle_time===point.time);if(row){focus(row.id);return;}const period={"5m":300,"15m":900,"1h":3600}[report?.timeframe]||300;const level=(report?.pressure_levels||[]).find(item=>Math.floor(Number(item.time)/period)*period===point.time);if(level)focusPressure(level,true);});document.getElementById('op-date-form').addEventListener('submit',event=>{event.preventDefault();first=true;selected=null;selectedPressure=null;refresh();});document.getElementById('op-reset').addEventListener('click',()=>chart.timeScale().fitContent());for(const id of ['op-price-source','op-delta-source'])document.getElementById(id).addEventListener('change',()=>{first=true;clearDetails();series.setData([]);volumeSeries.setData([]);refresh();});for(const node of document.querySelectorAll('.op-tier,#op-buy,#op-sell'))node.addEventListener('change',render);new ResizeObserver(()=>{chart.resize(host.clientWidth,host.clientHeight);drawSessionLines();}).observe(host);refresh();setInterval(refresh,10000);
})();
</script>
@endpush
