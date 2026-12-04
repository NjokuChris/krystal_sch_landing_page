<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Payment extends Model
{
    public const STATUS_PENDING              = 'pending';
    public const STATUS_PENDING_VERIFICATION = 'pending_verification';
    public const STATUS_UNPAID               = 'unpaid';
    public const STATUS_PAID                 = 'paid';
    public const STATUS_FAILED               = 'failed';
    public const STATUS_CANCELLED            = 'cancelled';

    public const PROVIDER_PAYSTACK      = 'paystack';
    public const PROVIDER_FLUTTERWAVE   = 'flutterwave';
    public const PROVIDER_BANK_TRANSFER = 'bank_transfer';
    public const PROVIDER_PAY_LATER     = 'pay_later';

    protected $fillable = [
        'user_id',
        'organisation_id',
        'reference',
        'provider',
        'provider_reference',
        'plan',
        'billing_cycle',
        'student_count',
        'amount',
        'currency',
        'status',
        'channel',
        'description',
        'due_at',
        'paid_at',
        'metadata',
        'gateway_response',
    ];

    protected $casts = [
        'student_count'    => 'integer',
        'amount'           => 'float',
        'due_at'           => 'datetime',
        'paid_at'          => 'datetime',
        'metadata'         => 'array',
        'gateway_response' => 'array',
    ];

    public static function generateReference(string $prefix = 'KRY-PAY'): string
    {
        return sprintf('%s-%s-%s', $prefix, now()->format('YmdHis'), strtoupper(Str::random(6)));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    public function isPayableOnline(): bool
    {
        return in_array($this->status, [
            self::STATUS_PENDING,
            self::STATUS_PENDING_VERIFICATION,
            self::STATUS_UNPAID,
            self::STATUS_FAILED,
            self::STATUS_CANCELLED,
        ], true) && $this->amount > 0;
    }
}
