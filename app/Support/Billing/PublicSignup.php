<?php

namespace App\Support\Billing;

use App\Models\PlatformSetting;

/**
 * Whether new organisations can sign up themselves (and start the free trial).
 * Switched from the platform console; until it is first saved there, the
 * PUBLIC_SIGNUP env value decides.
 */
final class PublicSignup
{
    public const KEY = 'billing.public_signup';

    public static function open(): bool
    {
        return (bool) PlatformSetting::get(self::KEY, config('billing.public_signup'));
    }
}
