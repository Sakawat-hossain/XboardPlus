<?php

namespace App\Jobs;

use App\Services\TrafficReportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessTrafficChunkJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;
    public int $timeout = 60;

    public function __construct(public readonly int $chunkId)
    {
        $this->onQueue('traffic_fetch');
    }

    public function backoff(): array
    {
        return [5, 15, 30, 60];
    }

    public function handle(?callable $redisEnqueue = null): void
    {
        app(TrafficReportService::class)->processChunk($this->chunkId, $redisEnqueue);
    }
}
