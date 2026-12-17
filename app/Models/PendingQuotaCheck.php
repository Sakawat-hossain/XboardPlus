<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PendingQuotaCheck extends Model
{
    protected $table = 'v2_pending_quota_checks';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];

    protected $casts = [
        'user_id' => 'integer',
        'traffic_report_id' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];
}
