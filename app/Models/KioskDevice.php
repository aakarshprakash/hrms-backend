<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Traits\HasBranchScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A shared phone or tablet at a branch where staff punch with their employee
 * code and PIN. Paired once with a short-lived code; afterwards it holds a
 * device token (only its SHA-256 is stored) that can punch for that branch
 * and nothing else. Revoking it stops it at once.
 */
class KioskDevice extends Model
{
    use BelongsToCompany, HasBranchScope;

    /** Pairing codes avoid look-alike characters (0/O, 1/I/L). */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    protected array $tenantParents = ['branch_id' => 'branches'];

    protected $fillable = ['branch_id', 'name', 'created_by'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'pairing_expires_at' => 'datetime',
            'paired_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    /** A new 8-character pairing code, valid for a day; any earlier code and token stop working. */
    public function issuePairingCode(): string
    {
        do {
            $code = collect(range(1, 8))->map(fn () => self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)])->implode('');
        } while (app(\App\Support\Tenancy\TenantContext::class)->withoutScoping(
            fn () => static::withoutGlobalScope(\App\Models\Scopes\BranchScope::class)->where('pairing_code', $code)->exists()
        ));

        $this->forceFill([
            'pairing_code' => $code,
            'pairing_expires_at' => now()->addDay(),
            'token_hash' => null,
            'paired_at' => null,
            'revoked_at' => null,
        ])->save();

        return $code;
    }

    /** Exchange the pairing code for the device token (returned once, stored hashed). */
    public function pair(): string
    {
        $token = Str::random(48);
        $this->forceFill([
            'token_hash' => hash('sha256', $token),
            'pairing_code' => null,
            'pairing_expires_at' => null,
            'paired_at' => now(),
            'last_seen_at' => now(),
        ])->save();

        return $token;
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null && $this->token_hash !== null;
    }

    public function state(): string
    {
        return match (true) {
            $this->revoked_at !== null => 'revoked',
            $this->token_hash !== null => 'paired',
            $this->pairing_code !== null && $this->pairing_expires_at?->isFuture() => 'waiting',
            default => 'expired',
        };
    }
}
