<?php

namespace App\Services;

use App\Models\DealStageSnapshot;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class IncrementalSyncService
{
    private Bitrix24Client $client;
    private RateLimitMiddleware $rateLimiter;
    private StageSyncService $stageSync;

    public function __construct(
        Bitrix24Client $client,
        RateLimitMiddleware $rateLimiter,
        StageSyncService $stageSync
    ) {
        $this->client = $client;
        $this->rateLimiter = $rateLimiter;
        $this->stageSync = $stageSync;
    }

    /**
     * Sync recent deal changes from Bitrix24
     *
     * @param array $dealIds Deal IDs to sync
     * @param Carbon $since Only sync deals modified after this time
     * @return void
     */
    public function syncRecentDeals(array $dealIds, Carbon $since): void
    {
        if (empty($dealIds)) {
            return;
        }

        $cacheKey = 'sync:recent_deals:' . md5(json_encode($dealIds) . $since->toIso8601String());
        $cacheTtl = config('bitrix.cache_ttl.sync_results', 60);

        // Check cache
        if (Cache::has($cacheKey)) {
            Log::debug('IncrementalSync: Recent deals cache hit', ['deal_count' => count($dealIds)]);
            return;
        }

        Log::info('IncrementalSync: Syncing recent deals', [
            'deal_count' => count($dealIds),
            'since' => $since->toIso8601String(),
        ]);

        $startTime = microtime(true);
        $synced = 0;

        foreach (array_chunk($dealIds, 50) as $chunk) {
            $deals = $this->fetchDealsFromBitrix($chunk, $since);

            foreach ($deals as $dealData) {
                $this->updateDealSnapshot($dealData);
                $synced++;
            }
        }

        $duration = round((microtime(true) - $startTime) * 1000);
        Log::info('IncrementalSync: Recent deals synced', [
            'synced' => $synced,
            'duration_ms' => $duration,
        ]);

        Cache::put($cacheKey, true, $cacheTtl);
    }

    /**
     * Sync task results for deals
     *
     * @param array $dealIds Deal IDs to sync
     * @param Carbon $periodStart Period start
     * @param Carbon $periodEnd Period end
     * @return void
     */
    public function syncTaskResults(array $dealIds, Carbon $periodStart, Carbon $periodEnd): void
    {
        if (empty($dealIds)) {
            return;
        }

        $cacheKey = 'sync:task_results:' . md5(json_encode($dealIds) . $periodStart->toIso8601String() . $periodEnd->toIso8601String());
        $cacheTtl = config('bitrix.cache_ttl.sync_results', 60);

        if (Cache::has($cacheKey)) {
            Log::debug('IncrementalSync: Task results cache hit', ['deal_count' => count($dealIds)]);
            return;
        }

        Log::info('IncrementalSync: Syncing task results', [
            'deal_count' => count($dealIds),
            'period' => [$periodStart->toIso8601String(), $periodEnd->toIso8601String()],
        ]);

        $startTime = microtime(true);
        $synced = 0;

        foreach ($dealIds as $dealId) {
            $tasks = $this->fetchTasksForDeal($dealId, $periodStart);

            if (empty($tasks)) {
                continue;
            }

            $taskIds = array_column($tasks, 'id');
            $results = $this->fetchTaskResults($taskIds);

            foreach ($tasks as $task) {
                $taskId = $task['id'];
                $result = $results[$taskId] ?? null;

                if ($result) {
                    $this->updateTaskResult($dealId, $result, $periodStart, $periodEnd);
                    $synced++;
                }
            }
        }

        $duration = round((microtime(true) - $startTime) * 1000);
        Log::info('IncrementalSync: Task results synced', [
            'synced' => $synced,
            'duration_ms' => $duration,
        ]);

        Cache::put($cacheKey, true, $cacheTtl);
    }

    /**
     * Sync stage history for deals
     *
     * @param array $dealIds Deal IDs to sync
     * @param Carbon $periodStart Period start
     * @param Carbon $periodEnd Period end
     * @return void
     */
    public function syncStageHistory(array $dealIds, Carbon $periodStart, Carbon $periodEnd): void
    {
        if (empty($dealIds)) {
            return;
        }

        $cacheKey = 'sync:stage_history:' . md5(json_encode($dealIds) . $periodStart->toIso8601String() . $periodEnd->toIso8601String());
        $cacheTtl = config('bitrix.cache_ttl.sync_results', 60);

        if (Cache::has($cacheKey)) {
            Log::debug('IncrementalSync: Stage history cache hit', ['deal_count' => count($dealIds)]);
            return;
        }

        Log::info('IncrementalSync: Syncing stage history', [
            'deal_count' => count($dealIds),
            'period' => [$periodStart->toIso8601String(), $periodEnd->toIso8601String()],
        ]);

        $startTime = microtime(true);
        $synced = 0;

        foreach ($dealIds as $dealId) {
            $history = $this->fetchStageHistory($dealId);

            foreach ($history as $item) {
                $timestampRaw = $item['__ts'] ?? $item['CREATED_TIME'] ?? $item['CREATED_DATE'] ?? null;
                if (!$timestampRaw) {
                    continue;
                }

                $changedAt = Carbon::parse($timestampRaw);
                if ($changedAt->lt($periodStart) || $changedAt->gt($periodEnd)) {
                    continue;
                }

                $stageId = $item['__stage_id'] ?? $item['STAGE_ID'] ?? $item['STATUS_ID'] ?? null;
                if (!$stageId) {
                    continue;
                }

                $this->upsertStageSnapshot($dealId, $stageId, $changedAt);
                $synced++;
            }
        }

        $duration = round((microtime(true) - $startTime) * 1000);
        Log::info('IncrementalSync: Stage history synced', [
            'synced' => $synced,
            'duration_ms' => $duration,
        ]);

        Cache::put($cacheKey, true, $cacheTtl);
    }

    /**
     * Fetch deals from Bitrix24 with rate limiting
     */
    private function fetchDealsFromBitrix(array $dealIds, Carbon $since): array
    {
        return $this->rateLimiter->throttle(function () use ($dealIds, $since) {
            $response = $this->client->get('crm.deal.list.json', [
                'filter' => [
                    'ID' => $dealIds,
                    '>=DATE_MODIFY' => $since->toIso8601String(),
                ],
                'select' => [
                    'ID',
                    'STAGE_ID',
                    'UF_CRM_1758696624647', // uf_crm_selected
                    'UF_CRM_1760529061059', // interview_completed
                    'DATE_MODIFY',
                    'ASSIGNED_BY_ID',
                    'ASSIGNED_BY_NAME',
                    'ASSIGNED_BY_LAST_NAME',
                    'ASSIGNED_BY_SECOND_NAME',
                    'UF_CRM_1731319113', // fallback assigned
                ],
            ]);

            return $response['result']['items'] ?? ($response['result'] ?? []);
        });
    }

    /**
     * Fetch tasks for a deal
     */
    private function fetchTasksForDeal(int $dealId, Carbon $since): array
    {
        return $this->rateLimiter->throttle(function () use ($dealId, $since) {
            $response = $this->client->get('tasks.task.list', [
                'filter' => [
                    'UF_CRM_TASK' => "D_{$dealId}",
                    '>=CHANGED_DATE' => $since->toIso8601String(),
                ],
                'select' => ['ID', 'TITLE', 'STATUS', 'CHANGED_DATE'],
            ]);

            return $response['result']['tasks'] ?? [];
        });
    }

    /**
     * Fetch task results in batch
     */
    private function fetchTaskResults(array $taskIds): array
    {
        if (empty($taskIds)) {
            return [];
        }

        $results = [];

        foreach (array_chunk($taskIds, 50) as $chunk) {
            foreach ($chunk as $taskId) {
                $taskResults = $this->rateLimiter->throttle(function () use ($taskId) {
                    $response = $this->client->get('tasks.task.result.list', [
                        'taskId' => $taskId,
                    ]);

                    return $response['result'] ?? [];
                });

                if (!empty($taskResults)) {
                    $latestResult = is_array($taskResults) ? end($taskResults) : $taskResults;
                    $results[$taskId] = $latestResult;
                }
            }
        }

        return $results;
    }

    /**
     * Fetch stage history for a deal
     */
    private function fetchStageHistory(int $dealId): array
    {
        return $this->rateLimiter->throttle(function () use ($dealId) {
            $allItems = [];

            foreach ($this->client->listAllStageHistory(['OWNER_ID' => $dealId]) as $page) {
                if (isset($page['error'])) {
                    break;
                }

                $items = $page['result']['items'] ?? ($page['result'] ?? []);
                if (is_array($items)) {
                    $allItems = array_merge($allItems, $items);
                }
            }

            return $allItems;
        });
    }

    /**
     * Update deal snapshot with fresh data
     * ТОЛЬКО обновляет assigned_by_id/name, НЕ трогает исторические interview_completed/uf_crm_selected
     */
    private function updateDealSnapshot(array $dealData): void
    {
        $dealId = (int) ($dealData['ID'] ?? 0);
        if ($dealId === 0) {
            return;
        }

        $assignedById = $dealData['ASSIGNED_BY_ID'] ?? null;
        $assignedByName = $this->composeUserName($dealData);

        // Если имя не получилось из crm.deal.list, запрашиваем через user.get
        if (empty($assignedByName) && !empty($assignedById)) {
            $assignedByName = $this->resolveUserName((string) $assignedById);
        }

        // Обновляем ТОЛЬКО assigned_by (не трогаем interview_completed и uf_crm_selected)
        DealStageSnapshot::where('deal_id', $dealId)
            ->update([
                'assigned_by_id' => $assignedById,
                'assigned_by_name' => $assignedByName,
                'synced_at' => now(),
            ]);
    }

    /**
     * Update task result in snapshots
     * Обновляет ТОЛЬКО записи после даты создания результата задачи
     */
    private function updateTaskResult(int $dealId, array $result, Carbon $periodStart, Carbon $periodEnd): void
    {
        $interviewResult = $result['text'] ?? $result['TEXT'] ?? null;
        $resultCreatedAt = isset($result['createdDate']) ? Carbon::parse($result['createdDate']) : null;

        if (empty($interviewResult) || !$resultCreatedAt) {
            return;
        }

        // Обновляем только снапшоты, созданные ПОСЛЕ результата задачи
        DealStageSnapshot::where('deal_id', $dealId)
            ->where('changed_at', '>=', $resultCreatedAt)
            ->update([
                'interview_result' => $interviewResult,
                'interview_completed' => true,
                'synced_at' => now(),
            ]);
    }

    /**
     * Upsert stage snapshot
     */
    private function upsertStageSnapshot(int $dealId, string $stageId, Carbon $changedAt): void
    {
        $stageName = $this->stageSync->getStageName($stageId) ?? $stageId;
        $baseData = $this->getSnapshotBaseData($dealId);

        DealStageSnapshot::updateOrCreate(
            [
                'deal_id' => $dealId,
                'changed_at' => $changedAt,
                'stage_id' => $stageId,
            ],
            array_merge($baseData, [
                'stage_name' => $stageName,
                'synced_at' => now(),
            ])
        );
    }

    /**
     * Get base data for snapshot from latest record
     */
    private function getSnapshotBaseData(int $dealId): array
    {
        $latest = DealStageSnapshot::where('deal_id', $dealId)
            ->orderBy('changed_at', 'desc')
            ->first();

        if (!$latest) {
            return [];
        }

        return [
            'deal_title' => $latest->deal_title,
            'assigned_by_id' => $latest->assigned_by_id,
            'assigned_by_name' => $latest->assigned_by_name,
            'category_id' => $latest->category_id,
            'source_id' => $latest->source_id,
            'source_description' => $latest->source_description,
            'city' => $latest->city,
            'vacancy_title' => $latest->vacancy_title,
            'candidate_name' => $latest->candidate_name,
            'customer_name' => $latest->customer_name,
            'deal_phone' => $latest->deal_phone,
            'deal_email' => $latest->deal_email,
            'uf_crm_selected' => $latest->uf_crm_selected,
            'interview_completed' => $latest->interview_completed,
            'interview_result' => $latest->interview_result,
        ];
    }

    /**
     * Compose user name from Bitrix data
     */
    private function composeUserName(array $bitrixData): ?string
    {
        $parts = array_filter([
            $bitrixData['ASSIGNED_BY_NAME'] ?? null,
            $bitrixData['ASSIGNED_BY_SECOND_NAME'] ?? null,
            $bitrixData['ASSIGNED_BY_LAST_NAME'] ?? null,
        ]);

        if (empty($parts)) {
            return null;
        }

        return trim(implode(' ', $parts));
    }

    /**
     * Resolve user name from Bitrix24 user.get API with caching
     */
    private function resolveUserName(string $userId): ?string
    {
        if ($userId === '') {
            return null;
        }

        $cacheKey = "user:name:{$userId}";
        $cacheTtl = config('bitrix.cache_ttl.user_names', 86400);

        return \Illuminate\Support\Facades\Cache::remember($cacheKey, $cacheTtl, function () use ($userId) {
            $response = $this->rateLimiter->throttle(function () use ($userId) {
                return $this->client->get('user.get', ['ID' => $userId]);
            });

            $users = $response['result']['users'] ?? ($response['result'] ?? []);

            if (is_array($users)) {
                $user = $users;
                if (isset($users[0])) {
                    $user = $users[0];
                }
            } else {
                $user = null;
            }

            if (!is_array($user)) {
                return null;
            }

            $parts = array_filter([
                $user['NAME'] ?? null,
                $user['SECOND_NAME'] ?? null,
                $user['LAST_NAME'] ?? null,
            ]);

            return empty($parts) ? null : trim(implode(' ', $parts));
        });
    }

    /**
     * Normalize boolean value from Bitrix24
     */
    private function normalizeBoolean($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        if (is_string($value)) {
            $normalized = trim(mb_strtolower($value));
            return in_array($normalized, ['1', 'y', 'yes', 'да', 'true'], true);
        }

        return false;
    }
}

