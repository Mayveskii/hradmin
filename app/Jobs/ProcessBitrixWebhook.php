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
            // Continue processing even if audit log fails
        }

        $event = $this->payload['event'] ?? null;
        
        Log::info('Processing Bitrix24 webhook', [
            'event' => $event,
            'data_keys' => array_keys($this->payload['data'] ?? []),
        ]);

        try {
            match ($event) {
                'ONCRMDEALUPDATE', 'ONCRMDEALADD' => $this->handleDealUpdate(),
                'ONTASKUPDATE', 'ONTASKADD' => $this->handleTaskUpdate(),
                default => Log::debug('Unhandled Bitrix24 event', ['event' => $event]),
            };
        } catch (\Throwable $e) {
            Log::error('Error processing Bitrix24 webhook', [
                'event' => $event,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    private function handleDealUpdate(): void
    {
        $dealId = $this->payload['data']['FIELDS']['ID'] ?? null;
        
        if (!$dealId) {
            Log::warning('Deal webhook without ID', ['payload' => $this->payload]);
            return;
        }

        Log::info('Syncing deal from webhook', ['deal_id' => $dealId]);

        $syncService = app(\App\Services\IncrementalSyncService::class);
        
        // Sync this specific deal (last minute of changes)
        $syncService->syncRecentDeals([(int) $dealId], now()->subMinute(1));
        
        // Sync task results for this deal (last hour)
        $syncService->syncTaskResults([(int) $dealId], now()->subHour(1), now());
        
        // Sync stage history for this deal (last hour)
        $syncService->syncStageHistory([(int) $dealId], now()->subHour(1), now());
    }

    private function handleTaskUpdate(): void
    {
        $taskId = $this->payload['data']['FIELDS']['ID'] ?? null;
        
        if (!$taskId) {
            Log::warning('Task webhook without ID', ['payload' => $this->payload]);
            return;
        }

        Log::info('Processing task update from webhook', ['task_id' => $taskId]);

        // Get task details to find related deal
        $client = app(\App\Services\Bitrix24Client::class);
        $response = $client->get('tasks.task.get', ['taskId' => $taskId]);
        
        $task = $response['result']['task'] ?? null;
        if (!$task) {
            Log::warning('Task not found', ['task_id' => $taskId]);
            return;
        }

        // Extract deal ID from UF_CRM_TASK field
        $ufCrmTask = $task['ufCrmTask'] ?? [];
        $dealId = null;
        
        foreach ($ufCrmTask as $crmLink) {
            if (str_starts_with($crmLink, 'D_')) {
                $dealId = (int) substr($crmLink, 2);
                break;
            }
        }

        if (!$dealId) {
            Log::debug('Task not linked to deal', ['task_id' => $taskId]);
            return;
        }

        Log::info('Syncing deal from task webhook', ['task_id' => $taskId, 'deal_id' => $dealId]);

        $syncService = app(\App\Services\IncrementalSyncService::class);
        
        // Sync task results for this deal
        $syncService->syncTaskResults([$dealId], now()->subHour(1), now());
        
        // Also sync deal data
        $syncService->syncRecentDeals([$dealId], now()->subMinute(1));
    }
}


