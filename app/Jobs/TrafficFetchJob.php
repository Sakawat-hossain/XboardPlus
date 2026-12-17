<?php

namespace App\Jobs;

use App\Services\TrafficReportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

class TrafficFetchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $data;
    protected $server;
    protected $protocol;
    protected $timestamp;
    protected string $receiptKey;

    public $tries = 3;
    public $timeout = 30;

    public function __construct(array $server, array $data, $protocol, int $timestamp, ?string $receiptKey = null)
    {
        $this->onQueue('traffic_fetch');
        $this->server = $server;
        $this->data = $data;
        $this->protocol = (string) $protocol;
        $this->timestamp = $timestamp;
        $this->receiptKey = $receiptKey ?: (string) Str::uuid();
    }

    public function backoff(): array
    {
        return [5, 15, 30];
    }

    public function handle(?callable $redisEnqueue = null): void
    {
        $key = $this->receiptKey ?: ('legacy-job-' . sha1(json_encode([$this->server['id'] ?? 0, $this->protocol, $this->timestamp, $this->data])));
        app(TrafficReportService::class)->applyLegacyFetchJob(
            $key,
            $this->server,
            $this->data,
            $this->protocol,
            $this->timestamp,
            $redisEnqueue
        );
    }
}
