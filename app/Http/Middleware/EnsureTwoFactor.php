<?php

namespace App\Http\Middleware;

use App\Support\Auth\TwoFactor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A user whose role requires 2FA but who hasn't enrolled may only set it up,
 * read their session, change their password or sign out.
 */
class EnsureTwoFactor
{
    private const ALLOWED = [
        'api/auth/me', 'api/auth/logout', 'api/auth/logout-all', 'api/auth/change-password',
        'api/auth/two-factor', 'api/auth/two-factor/*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $request->is(...self::ALLOWED) && TwoFactor::mustEnroll($user)) {
            return response()->json([
                'message' => 'Set up two-factor authentication to continue.',
                'code' => 'TWO_FACTOR_SETUP_REQUIRED',
            ], 403);
        }

        return $next($request);
    }
}
