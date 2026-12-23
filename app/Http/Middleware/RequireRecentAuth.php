<?php

namespace App\Http\Middleware;

use App\Support\Auth\TwoFactor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sensitive actions need a password or code confirmation (POST /auth/confirm)
 * on this token within the last few minutes.
 *
 * Optional parameters name request fields that trigger the check, e.g.
 * `recent.auth:role` only when the request changes the role.
 */
class RequireRecentAuth
{
    public function handle(Request $request, Closure $next, string ...$onlyWhenFields): Response
    {
        $applies = $onlyWhenFields === [] || $request->hasAny($onlyWhenFields);

        if ($applies && TwoFactor::stepUpEnforced() && ! TwoFactor::hasRecentStepUp($request)) {
            return response()->json([
                'message' => 'Please confirm your password to continue.',
                'code' => 'STEP_UP_REQUIRED',
            ], 403);
        }

        return $next($request);
    }
}
