<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Core\Services\HealthService;

class HealthController
{
    /**
     * GET /api/v1/health
     * Public — liveness only: the process is up and can answer. Never touches
     * a dependency, so it stays green during a database failover.
     */
    public function live(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'ok',
            'data' => [
                'status' => 'ok',
                'time' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * GET /api/v1/health/ready
     * Public — readiness: every dependency answered a real round trip.
     * 503 with the failing check named when one did not.
     */
    public function ready(HealthService $health): JsonResponse
    {
        $result = $health->ready();

        return response()->json([
            'success' => $result['ok'],
            'message' => $result['ok'] ? 'ready' : 'degraded',
            'data' => $result,
        ], $result['ok'] ? 200 : 503);
    }
}
