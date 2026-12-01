<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** The daily attendance summary sent to an organisation's owners: one row per day, so it goes out once. */
class AttendanceDigest extends Model
{
    use BelongsToCompany;

    protected array $tenantParents = [];

    protected $fillable = ['date', 'recipients', 'sent_at'];

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d', 'sent_at' => 'datetime'];
    }
}
