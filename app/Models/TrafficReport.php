<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrafficReport extends Model
{
    protected $table = 'v2_traffic_reports';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];

    protected $casts = [
        'server_id' => 'integer',
        'server_rate' => 'float',
        'accounting_date' => 'integer',
        'raw_u' => 'integer',
        'raw_d' => 'integer',
        'rated_u' => 'integer',
        'rated_d' => 'integer',
        'is_legacy' => 'boolean',
        'total_chunks' => 'integer',
        'completed_chunks' => 'integer',
        'completed_at' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    public function chunks(): HasMany
    {
        return $this->hasMany(TrafficReportChunk::class, 'traffic_report_id');
    }
}
