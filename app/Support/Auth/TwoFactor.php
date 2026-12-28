<?php

namespace App\Support\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * TOTP second factor: who must use it, code and recovery-code checks (each
 * single use), login challenges and step-up confirmations. State lives on
 * users.two_factor_* (secret and recovery hashes encrypted) and in the cache.
 */
final class TwoFactor
{
    public const ISSUER = 'PeopleNex';

    public const RECOVERY_CODE_COUNT = 8;

    public const RECOVERY_CODE_LENGTH = 10;

    // ── Policy ─────────────────────────────────────────────────────────────

    public static function enforced(): bool
    {
        return (bool) config('security.two_factor.enforce', true);
    }

    /** Owners, platform admins, and holders of payroll / sensitive / user-admin permissions. */
    public static function requiredByRole(User $user): bool
    {
        if ($user->isTenantAdmin() || $user->isPlatformAdmin()) {
            return true;
        }

        $required = config('security.two_factor.required_permissions', []);

        return $user->getAllPermissions()->pluck('name')->intersect($required)->isNotEmpty();
    }

    /** True when policy (with enforcement on) requires this user to use 2FA. */
    public static function required(User $user): bool
    {
        return self::enforced() && self::requiredByRole($user);
    }

    public static function mustEnroll(User $user): bool
    {
        return self::enforced() && ! $user->hasTwoFactorEnabled() && self::requiredByRole($user);
    }

    // ── Codes ──────────────────────────────────────────────────────────────

    /**
     * Accepts a TOTP code once: the matched time-step is recorded atomically,
     * so the same code (or an older one) is refused afterwards.
     */
    public static function verifyTotp(User $user, string $code): bool
    {
        if (! $user->two_factor_secret) {
            return false;
        }

        $step = Totp::verify($user->two_factor_secret, $code, $user->two_factor_last_step);
        if ($step === null) {
            return false;
        }

        // Compare-and-set, so two concurrent requests with one code can't both pass.
        $claimed = DB::table('users')->where('id', $user->id)
            ->where(fn ($q) => $q->whereNull('two_factor_last_step')->orWhere('two_factor_last_step', '<', $step))
            ->update(['two_factor_last_step' => $step]);

        if ($claimed !== 1) {
            return false;
        }

        $user->setRawAttributes(array_merge($user->getAttributes(), ['two_factor_last_step' => $step]), true);

        return true;
    }

    /** Consumes a recovery code (single use). */
    public static function useRecoveryCode(User $user, string $code): bool
    {
        $code = self::normalizeRecoveryCode($code);
        if (strlen($code) !== self::RECOVERY_CODE_LENGTH) {
            return false;
        }

        return DB::transaction(function () use ($user, $code) {
            // Row lock so a code can't be spent twice by concurrent requests.
            $raw = DB::table('users')->where('id', $user->id)->lockForUpdate()->value('two_factor_recovery_codes');
            $user->setRawAttributes(array_merge($user->getAttributes(), ['two_factor_recovery_codes' => $raw]), true);

            $hashes = $user->two_factor_recovery_codes ?? [];
            foreach ($hashes as $i => $hash) {
                if (Hash::check($code, $hash)) {
                    unset($hashes[$i]);
                    $user->forceFill(['two_factor_recovery_codes' => array_values($hashes)])->save();

                    return true;
                }
            }

            return false;
        });
    }

    /** A TOTP code, or failing that a recovery code, in one field. */
    public static function verifyAny(User $user, string $code): bool
    {
        return self::verifyTotp($user, $code) || self::useRecoveryCode($user, $code);
    }

    /**
     * Fresh recovery codes: stores only their hashes, returns the plain codes
     * to show once.
     *
     * @return list<string>
     */
    public static function regenerateRecoveryCodes(User $user): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $codes[] = strtolower(Str::random(self::RECOVERY_CODE_LENGTH));
        }

        $user->forceFill(['two_factor_recovery_codes' => array_map(fn ($c) => Hash::make($c), $codes)])->save();

        return $codes;
    }

    private static function normalizeRecoveryCode(string $code): string
    {
        return strtolower(preg_replace('/[\s-]+/', '', $code));
    }

    // ── Login challenge ────────────────────────────────────────────────────

    /** A single-use token standing in for "password checked" until the code arrives. */
    public static function issueChallenge(User $user): string
    {
        $token = Str::random(64);
        Cache::put(self::challengeKey($token), $user->id, self::challengeTtl());

        return $token;
    }

    public static function challengeUserId(string $token): ?int
    {
        $id = Cache::get(self::challengeKey($token));

        return $id ? (int) $id : null;
    }

    /** Spends the challenge; false when it was already used or has expired. */
    public static function consumeChallenge(string $token): bool
    {
        return Cache::pull(self::challengeKey($token)) !== null;
    }

    public static function challengeTtl(): int
    {
        return (int) config('security.two_factor.challenge_ttl', 300);
    }

    private static function challengeKey(string $token): string
    {
        return '2fa-challenge:' . hash('sha256', $token);
    }

    // ── Step-up ────────────────────────────────────────────────────────────

    public static function stepUpEnforced(): bool
    {
        return (bool) config('security.step_up.enforce', true);
    }

    public static function confirmStepUp(Request $request): Carbon
    {
        $until = now()->addMinutes((int) config('security.step_up.ttl_minutes', 15));
        Cache::put(self::stepUpKey($request), $until->getTimestamp(), $until);

        return $until;
    }

    public static function hasRecentStepUp(Request $request): bool
    {
        return (int) Cache::get(self::stepUpKey($request), 0) > now()->getTimestamp();
    }

    /** Per Sanctum token, so confirming on one device doesn't unlock another. */
    private static function stepUpKey(Request $request): string
    {
        $user = $request->user();
        $token = $user->currentAccessToken();
        $tokenId = is_object($token) && isset($token->id) ? 'token:' . $token->id
            // shortcut: cookie (stateful) sessions key by session id, or by user when there is no session.
            : ($request->hasSession() ? 'session:' . $request->session()->getId() : 'user');

        return 'step-up:' . $user->id . ':' . $tokenId;
    }
}
