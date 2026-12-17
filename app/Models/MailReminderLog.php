<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MailReminderLog extends Model
{
    protected $table = 'v2_mail_reminder_logs';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];

    protected $casts = [
        'user_id' => 'integer',
        'scheduled_for' => 'integer',
        'sent_at' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    public const STATUS_QUEUED = 'queued';
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_FAILED = 'failed';
}
