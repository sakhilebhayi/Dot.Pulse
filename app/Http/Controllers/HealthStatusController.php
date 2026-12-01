<?php

namespace App\Http\Controllers;

use App\Support\OpsHeartbeat;
use Illuminate\Http\JsonResponse;

/**
 * EA-6 O-05: GET /health/status for the fleet watchdog. No sign-in and no session (registered outside the web group),
 * numbers only: heartbeat ages, the failed-job count and a verdict. 200 when healthy, 503 when degraded.
 */
class HealthStatusController
{
    public function __invoke(): JsonResponse
    {
        $status = OpsHeartbeat::status();

        return response()
            ->json($status, $status['status'] === 'ok' ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
