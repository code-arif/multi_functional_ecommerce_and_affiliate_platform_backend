<?php

namespace Modules\Auth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Modules\Auth\Services\PrivacyService;
use Modules\Core\Traits\ApiResponse;

class AccountPrivacyController
{
    use ApiResponse;

    public function __construct(private PrivacyService $privacy)
    {
    }

    /**
     * GET /api/v1/auth/data-export
     * Everything we hold about the signed-in account, as JSON.
     */
    public function export(Request $request): JsonResponse
    {
        return $this->successResponse($this->privacy->export($request->user()), 'Your data export');
    }

    /**
     * DELETE /api/v1/auth/account
     * Erase the account. Blocked while goods or money are still in flight, and
     * always requires the current password (a stolen token alone cannot do this).
     */
    public function destroy(Request $request): JsonResponse
    {
        $request->validate([
            'password' => ['required', 'string'],
        ]);

        $user = $request->user();

        if (! Hash::check((string) $request->input('password'), $user->password)) {
            return $this->errorResponse('The password is incorrect.', null, 422);
        }

        if ($open = $this->privacy->openOrderCount($user)) {
            return $this->errorResponse(
                "You still have {$open} open order(s). Finish or cancel them before deleting your account.",
                null,
                422,
            );
        }

        $this->privacy->deleteAccount($user);

        return $this->successResponse(null, 'Your account has been deleted.');
    }
}
