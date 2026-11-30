<?php

namespace Modules\Shipping\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreShipmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'order_uuid'            => 'required|exists:orders,uuid',
            'vendor_uuid'           => 'nullable|exists:vendors,uuid',
            'courier_uuid'          => 'nullable|exists:couriers,uuid',
            'shipping_rate_uuid'    => 'nullable|exists:shipping_rates,uuid',
            'tracking_number'       => 'nullable|string|max:100',
            'carrier_tracking_code' => 'nullable|string|max:100',
            'method'                => 'nullable|string|max:50|in:standard,express,same_day,overnight,freight',
            'weight'                => 'nullable|numeric|min:0',
            'shipping_cost'         => 'nullable|numeric|min:0',
            'notes'                 => 'nullable|string|max:2000',
        ];
    }
}
