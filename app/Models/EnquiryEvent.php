<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** One line of an enquiry's history: captured, updated, a note, or handed to someone else. */
class EnquiryEvent extends Model
{
    use BelongsToCompany;

    protected array $tenantParents = ['enquiry_id' => 'enquiries'];

    protected $fillable = ['enquiry_id', 'user_id', 'type', 'body'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
