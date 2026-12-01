<?php

namespace Modules\Orders\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VendorUpdateOrderStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => [
                'required',
                'string',
                Rule::in([
                    'confirmed',
                    'processing',
                    'ready_to_ship',
                    'shipped',
                    'out_for_delivery',
                    'delivered',
                    'failed_delivery',
                    'returned',
                    'cancelled',
                ]),
            ],
            'note' => 'nullable|string|max:500',
        ];
    }
}
