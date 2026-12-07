<?php

namespace Modules\Support\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Support\Models\CannedResponse;

class CannedResponseController
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $responses = CannedResponse::query()
            ->when($request->category, fn ($q, $category) => $q->where('category', $category))
            ->when($request->search, fn ($q, $search) => $q->where('title', 'like', "%{$search}%"))
            ->orderBy('title')
            ->get();

        return $this->successResponse($responses);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title'    => ['required', 'string', 'max:120'],
            'body'     => ['required', 'string', 'max:4000'],
            'category' => ['nullable', 'string', 'max:60'],
        ]);

        $response = CannedResponse::create($validated + ['created_by' => $request->user()->id]);

        return $this->createdResponse($response, 'Canned response created.');
    }

    public function update(Request $request, CannedResponse $cannedResponse): JsonResponse
    {
        $validated = $request->validate([
            'title'    => ['sometimes', 'string', 'max:120'],
            'body'     => ['sometimes', 'string', 'max:4000'],
            'category' => ['nullable', 'string', 'max:60'],
        ]);

        $cannedResponse->update($validated);

        return $this->successResponse($cannedResponse->fresh(), 'Canned response updated.');
    }

    public function destroy(CannedResponse $cannedResponse): JsonResponse
    {
        $cannedResponse->delete();

        return $this->noContentResponse('Canned response deleted.');
    }
}
