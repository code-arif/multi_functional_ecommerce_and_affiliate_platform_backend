<?php

namespace Modules\Auth\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Auth\Services\TwoFactorService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step-up gate for money actions.
 *
 * Curated rather than global: only the routes that move money or release it
 * carry this middleware. A user who has not enrolled passes untouched — the
 * gate protects accounts that opted in, it does not force enrolment. A user who
 * has enrolled must either have answered a challenge within the step-up window
 * or send a fresh code in `X-2FA-Code` with this request.
 */
class TwoFactorMiddleware
{
    public function __construct(private TwoFactorService $twoFactor) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $this->twoFactor->isEnabled($user)) {
            return $next($request);
        }

        if ($this->twoFactor->isRecentlyVerified($user, optional($user->currentAccessToken())->created_at)) {
            return $next($request);
        }

        $code = (string) $request->header('X-2FA-Code', '');

        if ($code !== '' && $this->twoFactor->verifyAttempt($user, $code)) {
            $this->twoFactor->markVerified($user);

            return $next($request);
        }

        return response()->json([
            'success' => false,
            'message' => 'This action needs your two-factor code. Confirm it and try again.',
            'code' => 'two_factor_required',
        ], 423);
    }
}
