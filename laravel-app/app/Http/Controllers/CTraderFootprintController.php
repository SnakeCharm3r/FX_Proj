<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\Rule;

class CTraderFootprintController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'tf' => ['sometimes', Rule::in(['1m', '5m', '15m', '30m', '1h', '4h'])],
            'bars' => 'sometimes|integer|min:1|max:100',
        ]);
        $tf = $data['tf'] ?? '1m';
        $limit = $data['bars'] ?? 12;
        $prefix = "ctrader:xauusd:footprint:{$tf}";

        try {
            $latest = json_decode(Redis::get("{$prefix}:latest") ?: 'null', true);
            $raw = Redis::lrange("{$prefix}:history", 0, $limit - 1);
            $connection = json_decode(Redis::get('ctrader:xauusd:connection:status') ?: 'null', true);
        } catch (\Throwable) {
            return response()->json([
                'source' => 'pepperstone_ctrader', 'instrument' => 'XAUUSD', 'timeframe' => $tf,
                'status' => 'storage_unavailable', 'latest' => null, 'bars' => [],
            ], 503)->header('Cache-Control', 'no-store');
        }

        $bars = [];
        foreach ($raw as $json) {
            $bar = json_decode($json, true);
            if (is_array($bar) && isset($bar['time'])) $bars[(int) $bar['time']] = $bar;
        }
        if (is_array($latest) && isset($latest['time'])) $bars[(int) $latest['time']] = $latest;
        ksort($bars);
        $bars = array_values($bars);
        $updatedAt = is_array($latest) ? (int) ($latest['updated_at'] ?? 0) : null;
        $age = $updatedAt ? max(0, now()->timestamp - $updatedAt) : null;
        $lastMessageAt = is_array($connection) ? (int) ($connection['last_message_at'] ?? 0) : 0;
        $connectionAge = $lastMessageAt ? max(0, now()->timestamp - $lastMessageAt) : null;
        $transportConnected = is_array($connection)
            && in_array(($connection['state'] ?? ''), ['connected', 'authenticating'], true)
            && $connectionAge !== null && $connectionAge < 90;
        $quoteFresh = $age !== null && $age <= 60;
        $backfillState = is_array($connection) ? ($connection['backfill_state'] ?? 'unknown') : 'unknown';
        $status = $transportConnected
            ? ($backfillState === 'running' ? 'backfilling' : ($quoteFresh ? 'receiving' : 'connected_idle'))
            : (is_array($latest) ? 'stale' : 'offline');

        return response()->json([
            'source' => 'pepperstone_ctrader',
            'instrument' => 'XAUUSD',
            'timeframe' => $tf,
            'status' => $status,
            'connected' => $transportConnected,
            'connection_state' => $connection['state'] ?? 'unknown',
            'connection_age_seconds' => $connectionAge,
            'backfill_state' => $backfillState,
            'updated_at' => $updatedAt,
            'age_seconds' => $age,
            'delta_method' => 'midprice_tick_rule_estimate',
            'volume_semantics' => 'quote_update_count_not_traded_volume',
            'latest' => $latest,
            'bars' => $bars,
        ])->header('Cache-Control', 'no-store');
    }
}
