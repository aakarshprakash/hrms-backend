<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A user holding a temporary password (must_change_password) may only change
 * it, read their session or sign out. Enforced here, not just in the SPA.
 */
class EnsurePasswordChanged
{
    private const ALLOWED = ['api/auth/change-password', 'api/auth/me', 'api/auth/logout', 'api/auth/logout-all'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password && ! $request->is(...self::ALLOWED)) {
            return response()->json([
                'message' => 'You must change your password before continuing.',
                'code' => 'PASSWORD_CHANGE_REQUIRED',
            ], 403);
        }

        return $next($request);
    }
}
