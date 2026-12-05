<?php

namespace Modules\Payments\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class PaymentResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'uuid' => $this->uuid,
            'order_uuid'        => optional($this->order)?->uuid,
            'transaction_id'  => $this->transaction_id,
            'payment_method'  => $this->payment_method ?? $this->gateway,
            'payment_status'  => $this->payment_status ?? $this->status,
            'amount'          => (float) $this->amount,
            'fee'             => (float) ($this->fee ?? 0),
            'net'             => (float) ($this->net ?? $this->amount),
            'currency'        => $this->currency,
            'gateway'         => $this->gateway,
            'details'         => $this->payment_method_details,
            'paid_at'         => $this->paid_at,
            // Hosted gateways collect on the provider page; the storefront must
            // redirect the customer there instead of waiting for an inline result.
            'redirect_url'    => $this->gateway_response['redirect_url'] ?? null,
            'session_key'     => $this->gateway_response['session_key'] ?? null,
            'provider_status' => $this->gateway_response['provider_status'] ?? null,
            'created_at'      => $this->created_at,
            'transactions'    => TransactionResource::collection($this->whenLoaded('transactions')),
            'refunds'         => RefundResource::collection($this->whenLoaded('refunds')),
        ];
    }
}
