<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Models\KioskDevice;
use App\Models\Scopes\BranchScope;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A shop punch device: `Authorization: Kiosk <token>`. The token is looked up
 * by its SHA-256; a revoked device, or one whose organisation is suspended,
 * is refused. The request then runs inside that organisation, and the device
 * is available as `$request->attributes->get('kiosk')`.
 */
class AuthenticateKiosk
{
    public function __construct(private readonly TenantContext $context)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->header('Authorization');
        $token = str_starts_with($header, 'Kiosk ') ? trim(substr($header, 6)) : '';

        $device = $token === '' ? null : $this->context->withoutScoping(
            fn () => KioskDevice::withoutGlobalScope(BranchScope::class)->with('branch:id,name,timezone,company_id')
                ->where('token_hash', KioskDevice::hashToken($token))->first()
        );

        if (! $device || $device->revoked_at) {
            return response()->json(['message' => 'This device is not set up for punching any more. Pair it again from PeopleNex.', 'code' => 'KIOSK_REVOKED'], 401);
        }

        $company = $this->context->withoutScoping(fn () => Company::find($device->company_id));
        if (! $company || ! $company->isActive()) {
            return response()->json(['message' => 'This organisation’s account is not active.', 'code' => 'TENANT_SUSPENDED'], 403);
        }

        $this->context->set($device->company_id);
        $this->context->enforce();

        // Last seen, at most once a minute.
        if (! $device->last_seen_at || $device->last_seen_at->lt(now()->subMinute())) {
            KioskDevice::withoutGlobalScope(BranchScope::class)->whereKey($device->id)->update(['last_seen_at' => now()]);
        }

        $request->attributes->set('kiosk', $device);

        return $next($request);
    }
}
