<?php

namespace Modules\Shipping\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Shipping\Models\Courier;
use Modules\Shipping\Services\CourierWebhookService;

/**
 * P4.3 — provider-facing shipment callbacks.
 *
 * `POST /api/v1/shipping/webhook/{courier}` is public because the courier has
 * no session; the HMAC signature over the raw body is the authentication. Every
 * accepted callback lands in `courier_webhook_events` before it moves a shipment.
 */
class CourierWebhookController
{
    use ApiResponse;

    public function __construct(private readonly CourierWebhookService $webhooks)
    {
    }

    public function handle(Request $request, string $courier): JsonResponse
    {
        $record = Courier::where('slug', $courier)->first();

        if (! $record) {
            return $this->errorResponse('Unknown courier.', null, 404);
        }

        if (! $this->webhooks->verifySignature($record, $request)) {
            return $this->errorResponse('Invalid courier webhook signature.', null, 400);
        }

        $result = $this->webhooks->apply($record, $request->all());

        return $this->successResponse([
            'outcome'    => $result['outcome'],
            'event_uuid' => $result['event']->uuid,
            'reason'     => $result['reason'],
        ], 'ok');
    }
}
