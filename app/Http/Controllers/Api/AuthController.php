<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterEmployeeRequest;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Support\Access\Roles;
use App\Http\Middleware\EnforceIdleTimeout;
use App\Support\Access\SessionPayload;
use App\Support\Auth\DeviceLabel;
use App\Support\Auth\SecurityAudit;
use App\Support\Auth\TwoFactor;
use App\Support\Billing\Limits;
use App\Support\Mobile\MobileAccess;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private readonly TenantContext $context)
    {
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::where('email', strtolower($request->input('email')))->first();

        // Same message, and the same hashing time, whether the email or the password is wrong.
        $hash = $user?->password ?? self::dummyHash();
        if (! Hash::check($request->input('password'), $hash) || ! $user) {
            $this->logLoginFailure($request, $user, $user ? 'wrong_password' : 'unknown_email');

            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        try {
            $refusal = $this->admit($request, $user);
        } catch (ValidationException $e) {
            $this->logLoginFailure($request, $user, $user->is_active ? 'organisation_inactive' : 'account_inactive');
            throw $e;
        }
        if ($refusal) {
            $this->logLoginFailure($request, $user, 'mobile_refused');

            return $refusal;
        }

        // Password was right; the token waits for the second factor.
        if ($user->hasTwoFactorEnabled()) {
            return response()->json([
                'two_factor' => true,
                'challenge_token' => TwoFactor::issueChallenge($user),
                'expires_in' => TwoFactor::challengeTtl(),
            ]);
        }

        return $this->issueToken($request, $user);
    }

    /** Second login step: the challenge token from /auth/login plus a TOTP or recovery code. */
    public function twoFactorChallenge(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'challenge_token' => ['required', 'string', 'max:128'],
            'code' => ['required_without:recovery_code', 'nullable', 'string', 'max:16'],
            'recovery_code' => ['required_without:code', 'nullable', 'string', 'max:32'],
        ]);

        $userId = TwoFactor::challengeUserId($validated['challenge_token']);
        $user = $userId ? $this->context->withoutScoping(fn () => User::find($userId)) : null;
        if (! $user || ! $user->hasTwoFactorEnabled()) {
            return $this->challengeExpired();
        }

        if ($refusal = $this->admit($request, $user)) {
            return $refusal;
        }

        $method = ! empty($validated['code']) ? 'totp' : 'recovery_code';
        $passed = $method === 'totp'
            ? TwoFactor::verifyTotp($user, $validated['code'])
            : TwoFactor::useRecoveryCode($user, $validated['recovery_code']);

        if (! $passed) {
            activity('security')->causedBy($user)->performedOn($user)->event('two_factor_failed')
                ->withProperties(['method' => $method, 'ip' => $request->ip()])->log('Two-factor login failed');

            throw ValidationException::withMessages([
                $method === 'totp' ? 'code' : 'recovery_code' => ['The code is invalid or has already been used.'],
            ]);
        }

        // Single use: a parallel request that also passed loses here.
        if (! TwoFactor::consumeChallenge($validated['challenge_token'])) {
            return $this->challengeExpired();
        }

        activity('security')->causedBy($user)->performedOn($user)->event('two_factor_login')
            ->withProperties(['method' => $method, 'ip' => $request->ip()])->log('Signed in with two-factor');

        return $this->issueToken($request, $user);
    }

    private function challengeExpired(): JsonResponse
    {
        return response()->json([
            'message' => 'This sign-in attempt has expired. Please sign in again.',
            'code' => 'CHALLENGE_EXPIRED',
        ], 410);
    }

    /**
     * Account, organisation and mobile-app checks after the password, and the
     * tenant context for the session. A response means refused.
     */
    private function admit(Request $request, User $user): ?JsonResponse
    {
        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'email' => ['Your account has been deactivated. Contact your administrator.'],
            ]);
        }

        if ($user->company_id !== null) {
            $company = $this->context->withoutScoping(fn () => Company::find($user->company_id));

            if (! $company || ! $company->isActive()) {
                throw ValidationException::withMessages([
                    'email' => ['Your organisation\'s account is not active. Please contact support.'],
                ]);
            }
        }

        $this->context->set($user->company_id);
        $this->context->enforce();

        // The mobile app may be switched off platform-wide, for the plan or the organisation.
        if (MobileAccess::isMobile($request) && ! $user->isPlatformAdmin()
            && ($refusal = MobileAccess::refusal($request, $this->context->company()))) {
            return response()->json(['message' => $refusal[1], 'code' => $refusal[0]], 403);
        }

        return null;
    }

    private function issueToken(Request $request, User $user): JsonResponse
    {
        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->saveQuietly();

        $expiresAt = ($minutes = config('sanctum.expiration')) ? now()->addMinutes((int) $minutes) : null;
        $device = $this->deviceName($request);
        // The mobile flag sets the idle window (EnforceIdleTimeout); '*' keeps every ability.
        $abilities = MobileAccess::isMobile($request) ? ['*', EnforceIdleTimeout::MOBILE_ABILITY] : ['*'];
        $newToken = $user->createToken($device, $abilities, $expiresAt);
        $newToken->accessToken->forceFill([
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            'last_ip' => $request->ip(),
        ])->save();
        $token = $newToken->plainTextToken;

        // Check history before this login is recorded.
        SecurityAudit::alertIfNewDevice($user, $device, $request->ip());
        SecurityAudit::log('login', 'Signed in', $user, $user, ['device' => $device, 'session_id' => $newToken->accessToken->id]);

        return response()->json([
            'data' => array_merge(SessionPayload::for($user), [
                'token' => $token,
                'expires_at' => $expiresAt?->toIso8601String(),
            ]),
            'message' => 'Login successful.',
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        if (method_exists($token, 'delete')) {
            $token->delete();
        }
        SecurityAudit::log('logout', 'Signed out', $request->user(), $request->user());

        return response()->json([
            'data' => null,
            'message' => 'Logged out successfully.',
        ]);
    }

    /** Sign out of every device (e.g. after a lost phone). */
    public function logoutAll(Request $request): JsonResponse
    {
        $count = $request->user()->tokens()->delete();
        SecurityAudit::log('logout_all', 'Signed out of all devices', $request->user(), $request->user(), ['count' => $count]);

        return response()->json(['data' => null, 'message' => 'Signed out of all devices.']);
    }

    public function me(Request $request): JsonResponse
    {
        $payload = SessionPayload::for($request->user());

        return response()->json([
            'data' => array_merge($payload, [
                // Legacy top-level keys.
                'roles' => $payload['user']['roles'],
                'permissions' => $payload['user']['permissions'],
            ]),
            'message' => 'Authenticated user retrieved.',
        ]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', PasswordRule::min(8)->letters()->numbers()],
        ]);

        if (! Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => ['Your current password is incorrect.']]);
        }

        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'password_changed_at' => now(),
            'must_change_password' => false,
        ])->save();

        // Keep this session, end every other one.
        $currentId = $user->currentAccessToken()?->id;
        $revoked = $user->tokens()->when($currentId, fn ($q) => $q->where('id', '!=', $currentId))->delete();
        SecurityAudit::log('password_changed', 'Changed own password', $user, $user, ['other_sessions_revoked' => $revoked]);

        return response()->json(['data' => null, 'message' => 'Password changed. Other devices have been signed out.']);
    }

    public function register(RegisterEmployeeRequest $request): JsonResponse
    {
        $this->authorizeBranch($request->integer('branch_id'));
        if ($company = $this->context->company()) {
            Limits::assertCanAdd($company, 'employees');
        }

        $result = DB::transaction(function () use ($request) {
            $user = User::create([
                'name' => $request->name,
                'email' => strtolower($request->email),
                'password' => Hash::make($request->password),
                'branch_id' => $request->branch_id,
                'user_type' => 'employee',
            ]);

            $user->assignRole(Roles::EMPLOYEE);

            $employee = Employee::create([
                'branch_id' => $request->branch_id,
                'employee_code' => $request->employee_code,
                'first_name' => $request->first_name,
                'last_name' => $request->last_name,
                'email' => $request->email,
                'date_of_joining' => $request->date_of_joining,
                'employment_type' => $request->employment_type ?? 'full_time',
                'user_id' => $user->id,
            ]);

            $user->update(['employee_id' => $employee->id]);

            return ['user' => $user->fresh(), 'employee' => $employee];
        });

        return response()->json([
            'data' => $result,
            'message' => 'Employee registered successfully.',
        ], 201);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email']]);

        // Always the same answer, so the endpoint can't be used to discover
        // which emails have accounts.
        Password::sendResetLink(['email' => strtolower($request->input('email'))]);

        return response()->json([
            'data' => null,
            'message' => 'If an account exists for that email, a reset link has been sent.',
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::min(8)->letters()->numbers()],
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'password_changed_at' => now(),
                    'must_change_password' => false,
                ])->save();

                // A reset means the old password may be compromised.
                $user->tokens()->delete();
                SecurityAudit::log('password_reset_by_link', 'Reset password with an emailed link', $user, $user);
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return response()->json([
                'data' => null,
                'message' => __($status),
            ]);
        }

        throw ValidationException::withMessages([
            'email' => [__($status)],
        ]);
    }

    /** A real hash of a random value, so an unknown email costs a full hash check. */
    private static function dummyHash(): string
    {
        static $hash;

        return $hash ??= Hash::make(bin2hex(random_bytes(16)));
    }

    /** The app's own device name, else "Chrome on Windows" from the browser. */
    private function deviceName(Request $request): string
    {
        $name = trim((string) $request->input('device_name'));

        return mb_substr($name !== '' ? $name : DeviceLabel::from($request->userAgent()), 0, 120);
    }

    /** Never the password; the email as typed so attacks on unknown accounts show up too. */
    private function logLoginFailure(Request $request, ?User $user, string $reason): void
    {
        SecurityAudit::log('login_failed', 'Sign-in failed', null, $user, [
            'email' => mb_substr(strtolower((string) $request->input('email')), 0, 191),
            'reason' => $reason,
        ]);
    }
}
