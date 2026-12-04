<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Organisation extends Model
{
    protected $fillable = [
        'user_id',
        'school_name',
        'subdomain',
        'custom_domain',
        'school_type',
        'plan',
        'billing_cycle',
        'payment_method',
        'address',
        'city',
        'state',
        'phone',
        'website',
        'student_count',
        'status',
    ];

    protected $casts = [
        'student_count' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function outstandingBalance(): float
    {
        return (float) $this->payments()
            ->whereIn('status', [
                Payment::STATUS_PENDING,
                Payment::STATUS_PENDING_VERIFICATION,
                Payment::STATUS_UNPAID,
            ])
            ->sum('amount');
    }
}
