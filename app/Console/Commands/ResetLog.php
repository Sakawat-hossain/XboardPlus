<?php

namespace App\Console\Commands;

use App\Models\AdminAuditLog;
use App\Models\StatServer;
use App\Models\StatUser;
use Illuminate\Console\Command;

class ResetLog extends Command
{
    protected $signature = 'reset:log {--prune-stats : Explicitly prune StatUser/StatServer rows older than 2 months}';
    protected $description = 'Clean up aged admin audit logs while preserving historical usage records by default';

    public function handle()
    {
        if ($this->option('prune-stats')) {
            StatUser::where('record_at', '<', strtotime('-2 month', now()->timestamp))->delete();
            StatServer::where('record_at', '<', strtotime('-2 month', now()->timestamp))->delete();
        }
        AdminAuditLog::where('created_at', '<', strtotime('-3 month', now()->timestamp))->delete();
    }
}
