<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ActivitySyncService
{
    private Bitrix24Client $client;
    private string $cacheKey = 'bitrix24_activities';
    private int $cacheTtl = 1800; // 30 минут

    public function __construct(Bitrix24Client $client = null)
    {
        $this->client = $client ?? new Bitrix24Client();
    }

    /**
     * Получить активность для сделок за период
     */
    public function getDealActivities(array $dealIds, $startDate, $endDate): array
    {
        $activities = [];
        
        try {
            $filter = [
                'OWNER_TYPE_ID' => 2, // Сделки
                'OWNER_ID' => $dealIds,
                '>=CREATED_TIME' => $startDate,
                '<=CREATED_TIME' => $endDate,
            ];

            foreach ($this->client->listAllActivities($filter) as $page) {
                if (isset($page['error'])) {
                    Log::error("Activity API error: " . json_encode($page));
                    break;
                }

                $result = $page['result'] ?? [];
                if (empty($result)) {
                    break;
                }

                foreach ($result as $activity) {
                    $activities[] = [
                        'deal_id' => $activity['OWNER_ID'] ?? null,
                        'activity_id' => $activity['ID'] ?? null,
                        'type_id' => $activity['TYPE_ID'] ?? null,
                        'subject' => $activity['SUBJECT'] ?? '',
                        'created_by_id' => $activity['CREATED_BY_ID'] ?? null,
                        'created_time' => $activity['CREATED_TIME'] ?? null,
                        'description' => $activity['DESCRIPTION'] ?? '',
                    ];
                }
            }
        } catch (\Exception $e) {
            Log::error("Error fetching activities: " . $e->getMessage());
        }

        return $activities;
    }

    /**
     * Найти активность просмотра для перехода на C1:NEW
     */
    public function findViewActivityForStageChange(int $dealId, string $stageId, $stageChangeTime): ?array
    {
        if ($stageId !== 'C1:NEW') {
            return null;
        }

        try {
            // Ищем активность просмотра в течение 5 минут до изменения стадии
            $startTime = \Carbon\Carbon::parse($stageChangeTime)->subMinutes(5);
            $endTime = \Carbon\Carbon::parse($stageChangeTime);

            $filter = [
                'OWNER_TYPE_ID' => 2,
                'OWNER_ID' => $dealId,
                '>=CREATED_TIME' => $startTime->format('Y-m-d H:i:s'),
                '<=CREATED_TIME' => $endTime->format('Y-m-d H:i:s'),
                'TYPE_ID' => 1, // Тип активности: просмотр
            ];

            foreach ($this->client->listAllActivities($filter) as $page) {
                if (isset($page['error'])) {
                    continue;
                }

                $result = $page['result'] ?? [];
                if (empty($result)) {
                    continue;
                }

                // Возвращаем последнюю активность просмотра
                $lastActivity = end($result);
                if ($lastActivity) {
                    return [
                        'deal_id' => $lastActivity['OWNER_ID'] ?? null,
                        'viewed_by_id' => $lastActivity['CREATED_BY_ID'] ?? null,
                        'viewed_time' => $lastActivity['CREATED_TIME'] ?? null,
                    ];
                }
            }
        } catch (\Exception $e) {
            Log::error("Error finding view activity for deal {$dealId}: " . $e->getMessage());
        }

        return null;
    }

    /**
     * Получить информацию о пользователях
     */
    public function getUsersInfo(array $userIds): array
    {
        if (empty($userIds)) {
            return [];
        }

        $cacheKey = 'bitrix24_users_' . md5(implode(',', $userIds));
        
        return Cache::remember($cacheKey, $this->cacheTtl, function () use ($userIds) {
            $users = [];
            
            try {
                foreach ($this->client->getUsers($userIds) as $user) {
                    $users[$user['ID']] = trim($user['NAME'] . ' ' . $user['LAST_NAME']);
                }
            } catch (\Exception $e) {
                Log::error("Error fetching users info: " . $e->getMessage());
            }

            return $users;
        });
    }
}
