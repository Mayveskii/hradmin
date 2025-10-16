<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessBitrixWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public array $payload,
    ) {}

    public function handle(): void
    {
        // Persist raw payload for idempotency/auditing.
        try {
            DB::table('raw_b24_events')->insert([
                'event' => $this->payload['event'] ?? null,
                'payload' => json_encode($this->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'received_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to persist raw Bitrix24 payload', ['error' => $e->getMessage()]);
            throw $e;
        }

        // TODO: normalize/map and upsert into facts via dedicated jobs.
    }
}


