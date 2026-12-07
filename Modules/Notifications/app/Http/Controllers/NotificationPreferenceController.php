<?php

namespace Modules\Notifications\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Notifications\Models\NotificationPreference;

class NotificationPreferenceController
{
    use ApiResponse;

    /** Categories the mailbox exposes; SMS/push default to on. */
    public const CATEGORIES = ['orders', 'offers', 'support'];

    public function index(Request $request): JsonResponse
    {
        return $this->successResponse($this->map($request->user()->id));
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'preferences'                 => ['required', 'array'],
            'preferences.*.category'      => ['required', 'string', 'in:' . implode(',', self::CATEGORIES)],
            'preferences.*.sms'           => ['sometimes', 'boolean'],
            'preferences.*.push'          => ['sometimes', 'boolean'],
        ]);

        foreach ($validated['preferences'] as $row) {
            NotificationPreference::updateOrCreate(
                ['user_id' => $request->user()->id, 'category' => $row['category']],
                [
                    'sms'  => $row['sms'] ?? true,
                    'push' => $row['push'] ?? true,
                ],
            );
        }

        return $this->successResponse($this->map($request->user()->id), 'Preferences saved.');
    }

    /**
     * @return array<int, array{category: string, sms: bool, push: bool}>
     */
    private function map(int $userId): array
    {
        return array_map(fn (string $category) => [
            'category' => $category,
            'sms'      => NotificationPreference::allows($userId, $category, 'sms'),
            'push'     => NotificationPreference::allows($userId, $category, 'push'),
        ], self::CATEGORIES);
    }
}
