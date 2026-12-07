<?php

namespace Modules\Auth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Modules\Auth\Services\TwoFactorService;
use Modules\Core\Traits\ApiResponse;

class TwoFactorController
{
    use ApiResponse;

    public function __construct(private TwoFactorService $twoFactor) {}

    public function status(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->successResponse([
            'enabled' => $this->twoFactor->isEnabled($user),
            'confirmed_at' => $user->two_factor_confirmed_at,
            'pending' => $user->two_factor_secret !== null && ! $this->twoFactor->isEnabled($user),
            'step_up_minutes' => $this->twoFactor->stepUpMinutes(),
            'verified_until' => $this->twoFactor->isRecentlyVerified($user)
                ? $user->two_factor_verified_at->copy()->addMinutes($this->twoFactor->stepUpMinutes())
                : null,
        ], 'Two-factor status.');
    }

    /**
     * Stage a secret and return the one-time recovery codes. Nothing is enforced
     * until the code is confirmed.
     */
    public function enrol(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($this->twoFactor->isEnabled($user)) {
            return $this->errorResponse(
                'Two-factor is already on. Turn it off first to set up a new device.',
                null,
                422,
            );
        }

        $result = $this->twoFactor->enrol($user);

        return $this->successResponse([
            'secret' => $result['secret'],
            'otpauth_uri' => $result['uri'],
            'recovery_codes' => $result['recovery_codes'],
        ], 'Scan the code, then confirm with the six-digit code from your app.');
    }

    public function confirm(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20'],
        ]);

        $user = $request->user();

        if (! $user->two_factor_secret) {
            return $this->errorResponse('Start two-factor setup first.', null, 422);
        }

        if (! $this->twoFactor->confirm($user, $validated['code'])) {
            return $this->errorResponse('That code is not valid. Check your authenticator app.', null, 422);
        }

        // Enrolment is not a money step-up: the first challenge still has to be
        // answered when a payout or refund is submitted.
        return $this->successResponse(['enabled' => true], 'Two-factor authentication is on.');
    }

    /**
     * Exchange a code for a step-up window. Panels call this when a money action
     * answers 423, then replay the original request.
     */
    public function challenge(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20'],
        ]);

        $user = $request->user();

        if (! $this->twoFactor->isEnabled($user)) {
            return $this->errorResponse('Two-factor is not enabled on this account.', null, 422);
        }

        if (! $this->twoFactor->verifyAttempt($user, $validated['code'])) {
            return $this->errorResponse('That code is not valid.', null, 422);
        }

        $this->twoFactor->markVerified($user);

        return $this->successResponse([
            'verified_until' => now()->addMinutes($this->twoFactor->stepUpMinutes()),
        ], 'Confirmed.');
    }

    public function disable(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        $user = $request->user();

        if (! Hash::check($validated['password'], $user->password)) {
            return $this->errorResponse('That password is not correct.', null, 422);
        }

        $this->twoFactor->disable($user);

        return $this->successResponse(['enabled' => false], 'Two-factor authentication is off.');
    }
}
