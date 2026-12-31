<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A sale being worked on for an enquiry. It has no owner of its own: it goes wherever the enquiry goes. */
class EnquiryDeal extends Model
{
    use Audited, BelongsToCompany;

    protected string $auditLog = 'enquiries';

    protected array $tenantParents = ['enquiry_id' => 'enquiries'];

    /** shortcut: one fixed pipeline, make it a per-organisation setting when someone needs other stages. */
    public const STAGES = [
        'new' => 'New', 'demo' => 'Demo / test drive', 'quotation' => 'Quotation', 'finance' => 'Finance', 'booking' => 'Booking',
        'won' => 'Won', 'lost' => 'Lost',
    ];

    public const CLOSED = ['won', 'lost'];

    protected $fillable = ['enquiry_id', 'title', 'value', 'stage', 'expected_close_on', 'lost_reason', 'closed_at'];

    protected $attributes = ['stage' => 'new', 'value' => 0];

    protected function casts(): array
    {
        return ['value' => 'float', 'expected_close_on' => 'date:Y-m-d', 'closed_at' => 'datetime'];
    }

    public function enquiry()
    {
        return $this->belongsTo(Enquiry::class);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNotIn('stage', self::CLOSED);
    }

    public function toCard(): array
    {
        return $this->only(['id', 'enquiry_id', 'title', 'value', 'stage', 'lost_reason']) + ['expected_close_on' => $this->expected_close_on?->toDateString()];
    }
}
