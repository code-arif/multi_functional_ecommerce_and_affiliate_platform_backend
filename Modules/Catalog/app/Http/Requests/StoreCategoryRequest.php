<?php

namespace Modules\Catalog\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Traits\HasSlug;

class StoreCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'parent_uuid' => 'nullable|exists:categories,uuid',
            'name' => [
                'required',
                'string',
                'max:100',
                HasSlug::slugValidationRule(Category::class, null, 'category'),
            ],
            'description' => 'nullable|string|max:1000',
            'icon' => 'nullable|string|max:255',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'banner' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            'meta_title' => 'nullable|string|max:100',
            'meta_description' => 'nullable|string|max:255',
            'meta_keywords' => 'nullable|string|max:255',
            'sort_order' => 'nullable|integer|min:0',
            'is_featured' => 'boolean',
            'is_active' => 'boolean',
        ];

        if ($this->user() && ($this->user()->isAdmin() || $this->user()->isModerator())) {
            $rules['status'] = 'nullable|string|in:approved,pending,rejected';
            $rules['commission_rate'] = 'nullable|numeric|min:0|max:100';
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Category name is required.',
            'parent_uuid.exists' => 'The selected parent category does not exist.',
        ];
    }
}
