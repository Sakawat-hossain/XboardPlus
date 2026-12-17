<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StatReconciliation extends Model
{
    protected $table = 'v2_stat_reconciliations';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];

    protected $casts = [
        'record_at' => 'integer',
        'raw_server_total' => 'integer',
        'receipt_raw_total' => 'integer',
        'rated_user_total' => 'integer',
        'receipt_rated_total' => 'integer',
        'diff_raw' => 'integer',
        'diff_rated' => 'integer',
        'tolerance_bytes' => 'integer',
        'flagged' => 'boolean',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];
}
