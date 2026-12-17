<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NodeEnrollmentToken extends Model
{
    protected $table = 'v2_node_enrollment_tokens';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];

    protected $casts = [
        'machine_id' => 'integer',
        'expires_at' => 'integer',
        'used_at' => 'integer',
        'created_by' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    public function machine(): BelongsTo
    {
        return $this->belongsTo(ServerMachine::class, 'machine_id');
    }
}
