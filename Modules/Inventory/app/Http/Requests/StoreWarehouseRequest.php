<?php

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreWarehouseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'             => 'required|string|max:200',
            'code'             => 'nullable|string|max:50',
            'fulfillment_type' => 'nullable|string|in:vendor_warehouse,platform_hub,sortation_center',
            'priority'         => 'nullable|integer|min:1|max:999',
            'cutoff_time'      => 'nullable|string|max:10',
            'operating_days'   => 'nullable|array',
            'address_line_1'   => 'nullable|string|max:255',
            'address_line_2'   => 'nullable|string|max:255',
            'city'             => 'nullable|string|max:100',
            'state'            => 'nullable|string|max:100',
            'postal_code'      => 'nullable|string|max:20',
            'country'          => 'nullable|string|max:100',
            'latitude'         => 'nullable|numeric|between:-90,90',
            'longitude'        => 'nullable|numeric|between:-180,180',
            'contact_name'     => 'nullable|string|max:100',
            'contact_phone'    => 'nullable|string|max:20',
            'is_active'        => 'boolean',
            'is_default'       => 'boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Warehouse name is required.',
        ];
    }
}
