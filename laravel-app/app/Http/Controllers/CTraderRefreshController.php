<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\Process\Process;

class CTraderRefreshController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(in_array($request->ip(), ['127.0.0.1', '::1'], true), 403);

        $uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        abort_if($uid === null, 503, 'User service control is unavailable.');
        $runtimeDirectory = '/run/user/'.$uid;
        $process = new Process(
            ['/usr/bin/systemctl', '--user', 'restart', 'goldflow-ctrader.service', 'goldflow-engine.service'],
            null,
            [
                'XDG_RUNTIME_DIR' => $runtimeDirectory,
                'DBUS_SESSION_BUS_ADDRESS' => 'unix:path='.$runtimeDirectory.'/bus',
            ]
        );
        $process->setTimeout(15);
        $process->run();

        if (!$process->isSuccessful()) {
            report(new \RuntimeException('Could not restart goldflow-ctrader.service: '.trim($process->getErrorOutput() ?: $process->getOutput())));
            return response()->json([
                'status' => 'failed',
                'message' => 'The cTrader worker could not be restarted. Check the GoldFlow service status.',
            ], 503);
        }

        return response()->json([
            'status' => 'restarting',
            'message' => 'The cTrader feed and opportunity watcher restarted. cTrader will reconnect, backfill the last seven days, and recalculate opportunities.',
        ], 202);
    }
}
