<?php

namespace App\Console\Commands;

use App\Services\CTraderOpportunityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class ProcessCTraderOpportunities extends Command
{
    protected $signature = 'ctrader:process-opportunities {--backfill : Scan and notify findings from the latest complete seven-day replay}';
    protected $description = 'Scan live and backfilled Pepperstone cTrader delta signals and notify Telegram';

    public function handle(CTraderOpportunityService $service): int
    {
        $lock = Cache::lock('ctrader-opportunities-backfill', 300);
        if (!$lock->get()) return self::SUCCESS;
        try {
            $queued = $this->option('backfill') ? $service->queueRecentBackfill() : null;
            $backfill = $service->processPending();
            $live = $service->processLive();
            $state = ['queued_backfill'=>$queued,'backfill'=>$backfill,'live'=>$live];
            $this->line('cTrader opportunities · '.json_encode($state));
            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
