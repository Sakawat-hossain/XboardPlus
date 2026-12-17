<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrafficReportChunk extends Model
{
    protected $table = 'v2_traffic_report_chunks';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];

    protected $casts = [
        'traffic_report_id' => 'integer',
        'chunk_index' => 'integer',
        'payload' => 'array',
        'quota_enqueued' => 'boolean',
        'applied_at' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    public const STATUS_PENDING = 'pending';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    public function report(): BelongsTo
    {
        return $this->belongsTo(TrafficReport::class, 'traffic_report_id');
    }
}
