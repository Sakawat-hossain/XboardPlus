<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NodeSyncDelivery extends Model
{
    protected $table = 'v2_node_sync_deliveries';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];

    protected $casts = [
        'node_id' => 'integer',
        'user_id' => 'integer',
        'revision' => 'integer',
        'attempts' => 'integer',
        'next_retry_at' => 'integer',
        'published_at' => 'integer',
        'socket_accepted_at' => 'integer',
        'confirmed_at' => 'integer',
        'payload' => 'array',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    public const STATUS_PENDING = 'pending';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_SOCKET_ACCEPTED = 'socket_accepted';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_SUPERSEDED = 'superseded';

    public static function allocateRevision(): int
    {
        return (int) round(microtime(true) * 1000000);
    }
}
