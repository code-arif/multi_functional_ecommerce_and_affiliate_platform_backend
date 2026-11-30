<?php

namespace Modules\Cms\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Cms\Models\Banner;

class UpdateBannerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (!$this->has('ends_at') && $this->filled('expires_at')) {
            $this->merge(['ends_at' => $this->input('expires_at')]);
        }

        if ($this->has('sort_order') && ($this->input('sort_order') === '' || $this->input('sort_order') === null)) {
            $this->merge(['sort_order' => 0]);
        }

        foreach (['starts_at', 'ends_at', 'subtitle', 'description', 'badge', 'price_note', 'link', 'button_text'] as $nullable) {
            if ($this->has($nullable) && $this->input($nullable) === '') {
                $this->merge([$nullable => null]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'title'        => 'sometimes|string|max:200',
            'subtitle'     => 'nullable|string|max:500',
            'description'  => 'nullable|string',
            'badge'        => 'nullable|string|max:100',
            'price_note'   => 'nullable|string|max:150',
            'image'        => 'nullable|image|mimes:jpg,jpeg,png,webp,gif|max:5120',
            'mobile_image' => 'nullable|image|mimes:jpg,jpeg,png,webp,gif|max:5120',
            'link'         => 'nullable|string|max:500',
            'button_text'  => 'nullable|string|max:100',
            'position'     => ['sometimes', 'string', 'max:60', Rule::in(Banner::POSITIONS)],
            'sort_order'   => 'nullable|integer|min:0',
            'is_active'    => 'nullable|boolean',
            'starts_at'    => 'nullable|date',
            'ends_at'      => 'nullable|date|after_or_equal:starts_at',
        ];
    }
}
