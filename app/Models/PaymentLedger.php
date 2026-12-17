<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentLedger extends Model
{
    protected $table = 'v2_payment_ledger';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];

    protected $casts = [
        'order_id' => 'integer',
        'user_id' => 'integer',
        'payment_id' => 'integer',
        'verified_amount' => 'integer',
        'expected_amount' => 'integer',
        'handling_amount' => 'integer',
        'balance_delta' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    public const OUTCOME_FULFILLED = 'fulfilled';
    public const OUTCOME_LATE_BALANCE_CREDIT = 'late_balance_credit';
    public const OUTCOME_DUPLICATE_IGNORED = 'duplicate_ignored';
    public const OUTCOME_RECONCILIATION_REQUIRED = 'reconciliation_required';

    public const RECON_NONE = 'none';
    public const RECON_PENDING = 'pending';
    public const RECON_RESOLVED = 'resolved';
}
