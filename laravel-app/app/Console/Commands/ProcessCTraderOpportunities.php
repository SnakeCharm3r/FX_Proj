<?php

namespace App\Console\Commands;

use App\Services\CTraderOpportunityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class ProcessCTraderOpportunities extends Command
{
    protected $signature = 'ctrader:process-opportunities';
    protected $description = 'Recalculate Pepperstone cTrader opportunities after a history backfill and notify Telegram';

    public function handle(CTraderOpportunityService $service): int
    {
        $lock = Cache::lock('ctrader-opportunities-backfill', 300);
        if (!$lock->get()) return self::SUCCESS;
        try {
            $state = $service->processPending();
            $this->line('cTrader opportunities · '.json_encode($state));
            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
