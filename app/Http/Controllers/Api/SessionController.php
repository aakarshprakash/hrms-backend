<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceIdleTimeout;
use App\Support\Auth\SecurityAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/** The signed-in user's own sessions (Sanctum tokens): list, sign out one, sign out the rest. */
class SessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $currentId = $this->currentId($request);

        $sessions = $request->user()->tokens()
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('last_used_at')->orderByDesc('id')
            ->get()
            ->map(fn (PersonalAccessToken $t) => [
                'id' => $t->id,
                'device' => $t->name,
                'ip' => $t->last_ip ?? $t->ip_address,
                'is_mobile' => EnforceIdleTimeout::isMobileToken($t),
                'created_at' => $t->created_at,
                'last_used_at' => $t->last_used_at,
                'is_current' => $t->id === $currentId,
            ]);

        SecurityAudit::log('sessions_viewed', 'Viewed signed-in devices', $request->user(), $request->user(), ['count' => $sessions->count()]);

        return response()->json(['data' => $sessions]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $token = $user->tokens()->whereKey($id)->firstOrFail();
        $token->delete();

        SecurityAudit::log('session_revoked', "Signed out {$token->name}", $user, $user,
            ['session_id' => $token->id, 'session_device' => $token->name, 'was_current' => $token->id === $this->currentId($request)]);

        return response()->json(['data' => null, 'message' => 'Device signed out.']);
    }

    public function destroyOthers(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentId = $this->currentId($request);
        $count = $user->tokens()->when($currentId, fn ($q) => $q->where('id', '!=', $currentId))->delete();

        SecurityAudit::log('sessions_revoked_others', 'Signed out all other devices', $user, $user, ['count' => $count]);

        return response()->json(['data' => ['revoked' => $count], 'message' => 'Signed out of all other devices.']);
    }

    private function currentId(Request $request): ?int
    {
        $token = $request->user()->currentAccessToken();

        return $token instanceof PersonalAccessToken ? $token->id : null;
    }
}
