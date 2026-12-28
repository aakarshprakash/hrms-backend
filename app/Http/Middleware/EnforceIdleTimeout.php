<?php

namespace App\Http\Middleware;

use App\Support\Auth\SecurityAudit;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends a session that has sat unused too long: 30 minutes for the web app
 * (shared shop PCs), 30 days for the mobile app. Kiosk devices don't use
 * Sanctum tokens and are unaffected.
 *
 * Sanctum stamps last_used_at during authentication, before any middleware
 * runs, so remember() (a TokenAuthenticated listener) keeps the previous value
 * on the request for handle() to judge.
 */
class EnforceIdleTimeout
{
    private const PREVIOUS_USE = 'sanctum.previous_last_used_at';

    /** Ability added to tokens minted for the mobile app (X-Client: mobile) at login. */
    public const MOBILE_ABILITY = 'client:mobile';

    public static function remember(TokenAuthenticated $event): void
    {
        request()->attributes->set(self::PREVIOUS_USE, $event->token->last_used_at);
    }

    public static function isMobileToken(PersonalAccessToken $token): bool
    {
        // Legacy: app tokens minted before the ability existed are named "PeopleNex <platform>".
        return in_array(self::MOBILE_ABILITY, (array) $token->abilities, true)
            || ($token->ip_address === null && str_starts_with((string) $token->name, 'PeopleNex '));
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();
        // Cookie sessions (TransientToken) and test doubles have no stored token to judge.
        if (! $token instanceof PersonalAccessToken || ! $token->exists) {
            return $next($request);
        }

        $mobile = self::isMobileToken($token);
        $previous = $request->attributes->get(self::PREVIOUS_USE);
        $cutoff = $mobile
            ? now()->subDays((int) config('security.session.mobile_idle_days', 30))
            : now()->subMinutes($minutes = (int) config('security.session.idle_minutes', 30));

        if ($previous && $previous->lt($cutoff)) {
            $token->delete();
            SecurityAudit::log('session_idle_expired', 'Signed out after inactivity', $user, $user,
                ['session_id' => $token->id, 'session_device' => $token->name, 'client' => $mobile ? 'mobile' : 'web']);

            return response()->json([
                'message' => $mobile
                    ? 'You were signed out after a long period of inactivity. Please sign in again.'
                    : "Signed out after {$minutes} minutes of inactivity. Please sign in again.",
                'code' => 'SESSION_IDLE_EXPIRED',
            ], 401);
        }

        if ($token->last_ip !== $request->ip()) {
            $token->forceFill(['last_ip' => $request->ip()])->saveQuietly();
        }

        return $next($request);
    }
}
