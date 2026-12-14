@extends('layouts.app')
@section('title', 'cTrader XAUUSD Tick Footprint')
@section('content')
<div class="d-flex justify-content-between flex-wrap gap-3 mb-3">
 <div>
  <h5 class="mb-1"><i class="bi bi-grid-1x2 me-2" style="color:var(--gold)"></i>XAUUSD · cTrader Tick Footprint</h5>
  <small style="color:var(--text-muted-custom)">Pepperstone broker quote activity, stored separately from ClusterDelta.</small>
 </div>
 <div class="d-flex gap-2 align-items-center">
  <select id="ctf-tf" class="form-select form-select-sm" aria-label="cTrader timeframe" style="width:90px">
   @foreach(['1m','5m','15m','30m','1h','4h'] as $tf)<option value="{{ $tf }}">{{ $tf }}</option>@endforeach
  </select>
  <button id="ctf-refresh" class="btn btn-sm btn-outline-warning" type="button">Refresh</button>
 </div>
</div>
<div class="card-panel p-3 mb-3" role="status" aria-live="polite">
 <div id="ctf-status">Checking cTrader feed…</div>
 <div class="small mt-2" style="color:var(--text-muted-custom)">
  This is a <strong>tick-count estimate</strong>. Bid/Ask columns count broker quote updates; estimated delta counts up/down mid-price ticks. cTrader does not supply executed bid/ask trade volume here, so this is not an exchange-style traded-volume footprint.
 </div>
</div>
<div class="row g-2 mb-3">
 @foreach(['bid'=>'Bid quote updates','ask'=>'Ask quote updates','buy'=>'Up ticks','sell'=>'Down ticks','delta'=>'Estimated delta','poc'=>'Quote-activity POC'] as $id=>$label)
 <div class="col-6 col-md-4 col-xl-2"><div class="metric-pill"><div class="label">{{ $label }}</div><div class="value" id="ctf-{{ $id }}">—</div></div></div>
 @endforeach
</div>
<div class="card-panel mb-3">
 <div class="card-header-custom"><span>Latest developing price ladder</span><small id="ctf-updated">—</small></div>
 <div class="table-responsive" style="max-height:600px;overflow:auto">
  <table class="table of-table mb-0"><thead><tr><th>Price</th><th>Bid quote updates</th><th>Ask quote updates</th><th>Up ticks</th><th>Down ticks</th><th>Estimated delta</th></tr></thead><tbody id="ctf-levels"></tbody></table>
 </div>
 <div id="ctf-empty" class="p-4 text-center" style="color:var(--text-muted-custom)">Waiting for cTrader XAUUSD quote ticks.</div>
</div>
<div class="card-panel">
 <div class="card-header-custom"><span>Recent cTrader bars</span><small>Quote updates and tick-rule estimate · not traded volume</small></div>
 <div class="table-responsive"><table class="table of-table mb-0"><thead><tr><th>Candle UTC</th><th>Bid updates</th><th>Ask updates</th><th>Up ticks</th><th>Down ticks</th><th>Estimated delta</th><th>Close</th></tr></thead><tbody id="ctf-bars"></tbody></table></div>
</div>
@endsection
@push('scripts')
<script>
(() => {
 const tf=document.getElementById('ctf-tf'), status=document.getElementById('ctf-status');
 const number=n=>Number(n||0).toLocaleString('en-US',{maximumFractionDigits:2});
 const price=n=>Number(n||0).toFixed(2);
 const utc=t=>new Date(Number(t)*1000).toISOString().slice(5,16).replace('T',' ');
 function cell(row,value){const td=document.createElement('td');td.textContent=String(value);row.appendChild(td);}
 function rowFrom(values){const tr=document.createElement('tr');values.forEach(v=>cell(tr,v));return tr;}
 async function refresh(){
  try{
   const response=await fetch('/api/ctrader/footprint?tf='+encodeURIComponent(tf.value)+'&bars=12',{cache:'no-store'});
   const data=await response.json();if(!response.ok)throw new Error('request failed');
   const latest=data.latest;
   const receiving=data.status==='receiving';
   status.textContent=!latest?'Waiting for first XAUUSD quote':receiving?'Receiving Pepperstone cTrader demo quote ticks':'cTrader quote feed stale';
   status.style.color=receiving?'var(--green-bull)':'var(--gold)';
   document.getElementById('ctf-updated').textContent=data.updated_at?new Date(data.updated_at*1000).toLocaleTimeString()+' · '+number(data.age_seconds)+'s ago':'—';
   const levels=document.getElementById('ctf-levels'), bars=document.getElementById('ctf-bars');levels.replaceChildren();bars.replaceChildren();
   document.getElementById('ctf-empty').style.display=latest?.levels?.length?'none':'block';
   if(latest){
    document.getElementById('ctf-bid').textContent=number(latest.bid_quote_updates);
    document.getElementById('ctf-ask').textContent=number(latest.ask_quote_updates);
    document.getElementById('ctf-buy').textContent=number(latest.buy_ticks);
    document.getElementById('ctf-sell').textContent=number(latest.sell_ticks);
    document.getElementById('ctf-delta').textContent=number(latest.delta_ticks);
    document.getElementById('ctf-poc').textContent=latest.poc_quote_activity==null?'—':price(latest.poc_quote_activity);
    [...(latest.levels||[])].reverse().forEach(level=>levels.appendChild(rowFrom([
     price(level.price),number(level.bid_quote_updates),number(level.ask_quote_updates),number(level.buy_ticks),number(level.sell_ticks),number(level.buy_ticks-level.sell_ticks)
    ])));
   }
   (data.bars||[]).slice().reverse().forEach(bar=>bars.appendChild(rowFrom([
    utc(bar.time)+' UTC'+(bar.closed?'':' · developing'),number(bar.bid_quote_updates),number(bar.ask_quote_updates),
    number(bar.buy_ticks),number(bar.sell_ticks),number(bar.delta_ticks),price(bar.close)
   ])));
  }catch(_){status.textContent='cTrader footprint endpoint unavailable';status.style.color='var(--red-bear)';}
 }
 tf.addEventListener('change',refresh);document.getElementById('ctf-refresh').addEventListener('click',refresh);
 refresh();setInterval(refresh,5000);
})();
</script>
@endpush
