<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Auth\Totp;
use App\Support\Auth\TwoFactor;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * TOTP enrolment for the signed-in user, and step-up confirmation
 * (POST /auth/confirm) for sensitive actions.
 */
class TwoFactorController extends Controller
{
    public function __construct(private readonly TenantContext $context)
    {
    }

    /** A new, unconfirmed secret for the authenticator app. */
    public function setup(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->hasTwoFactorEnabled()) {
            return response()->json([
                'message' => 'Two-factor authentication is already on. Turn it off first to set up a new device.',
                'code' => 'TWO_FACTOR_ALREADY_ENABLED',
            ], 422);
        }

        $secret = Totp::generateSecret();
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_step' => null,
        ])->save();

        $this->audit($user, 'two_factor_setup_started', 'Two-factor setup started');

        return response()->json([
            'secret' => $secret,
            'otpauth_url' => Totp::otpauthUrl($secret, $this->label($user), TwoFactor::ISSUER),
        ]);
    }

    /** The first code from the app proves the secret was saved; turns 2FA on. */
    public function confirm(Request $request): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:16']]);
        $user = $request->user();

        if ($user->hasTwoFactorEnabled() || ! $user->two_factor_secret) {
            return response()->json([
                'message' => 'Start two-factor setup first.',
                'code' => 'TWO_FACTOR_NOT_PENDING',
            ], 422);
        }

        if (! TwoFactor::verifyTotp($user, $validated['code'])) {
            $this->audit($user, 'two_factor_confirm_failed', 'Two-factor confirmation failed', $request);
            throw ValidationException::withMessages(['code' => ['The code is invalid. Check the time on your phone and try again.']]);
        }

        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        $codes = TwoFactor::regenerateRecoveryCodes($user);

        $this->audit($user, 'two_factor_enabled', 'Two-factor authentication turned on', $request);

        return response()->json(['recovery_codes' => $codes]);
    }

    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        $validated = $request->validate(['password' => ['required', 'string']]);
        $user = $request->user();

        $this->assertPassword($user, $validated['password'], $request, 'two_factor_recovery_codes_failed');
        if (! $user->hasTwoFactorEnabled()) {
            return response()->json(['message' => 'Two-factor authentication is not on.', 'code' => 'TWO_FACTOR_NOT_ENABLED'], 422);
        }

        $codes = TwoFactor::regenerateRecoveryCodes($user);
        $this->audit($user, 'two_factor_recovery_codes_regenerated', 'Recovery codes regenerated', $request);

        return response()->json(['recovery_codes' => $codes]);
    }

    public function disable(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string'],
            'code' => ['required', 'string', 'max:32'],
        ]);
        $user = $request->user();

        if (TwoFactor::required($user)) {
            $this->audit($user, 'two_factor_disable_refused', 'Two-factor disable refused: required for role', $request);

            return response()->json([
                'message' => 'Your role requires two-factor authentication, so it cannot be turned off.',
                'code' => 'TWO_FACTOR_REQUIRED_FOR_ROLE',
            ], 422);
        }

        $this->assertPassword($user, $validated['password'], $request, 'two_factor_disable_failed');
        if ($user->hasTwoFactorEnabled() && ! TwoFactor::verifyAny($user, $validated['code'])) {
            $this->audit($user, 'two_factor_disable_failed', 'Two-factor disable failed: bad code', $request);
            throw ValidationException::withMessages(['code' => ['The code is invalid or has already been used.']]);
        }

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_step' => null,
        ])->save();

        $this->audit($user, 'two_factor_disabled', 'Two-factor authentication turned off', $request);

        return response()->json(['message' => 'Two-factor authentication turned off.']);
    }

    /** Step-up: re-prove identity on this token before a sensitive action. */
    public function confirmIdentity(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required_without:code', 'nullable', 'string'],
            'code' => ['required_without:password', 'nullable', 'string', 'max:32'],
        ]);
        $user = $request->user();

        $passed = ! empty($validated['password'])
            ? Hash::check($validated['password'], $user->password)
            : $user->hasTwoFactorEnabled() && TwoFactor::verifyAny($user, $validated['code']);

        if (! $passed) {
            $this->audit($user, 'step_up_failed', 'Re-authentication failed', $request);
            $field = ! empty($validated['password']) ? 'password' : 'code';
            throw ValidationException::withMessages([$field => ['That did not match. Please try again.']]);
        }

        $until = TwoFactor::confirmStepUp($request);
        $this->audit($user, 'step_up_confirmed', 'Re-authenticated for a sensitive action', $request);

        return response()->json(['confirmed_until' => $until->toIso8601String()]);
    }

    private function assertPassword(User $user, string $password, Request $request, string $failEvent): void
    {
        if (! Hash::check($password, $user->password)) {
            $this->audit($user, $failEvent, 'Two-factor change failed: wrong password', $request);
            throw ValidationException::withMessages(['password' => ['Your password is incorrect.']]);
        }
    }

    /** "<Company>:<email>" (the issuer is sent separately), URL-encoded for the otpauth path. */
    private function label(User $user): string
    {
        $company = $this->context->company()?->name;

        return $company
            ? rawurlencode($company) . ':' . rawurlencode($user->email)
            : rawurlencode($user->email);
    }

    private function audit(User $user, string $event, string $message, ?Request $request = null): void
    {
        activity('security')->causedBy($user)->performedOn($user)->event($event)
            ->withProperties(['ip' => $request?->ip() ?? request()->ip()])->log($message);
    }
}
