<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class StageSyncService
{
    private Bitrix24Client $client;
    private string $cacheKey = 'bitrix24_stages';
    private int $cacheTtl = 3600; // 1 час

    public function __construct(Bitrix24Client $client = null)
    {
        $this->client = $client ?? new Bitrix24Client();
    }

    /**
     * Получить все стадии сделок из Bitrix24 с кэшированием
     */
    public function getAllStages(): array
    {
        return Cache::remember($this->cacheKey, $this->cacheTtl, function () {
            return $this->fetchStagesFromBitrix();
        });
    }

    /**
     * Получить название стадии по ID
     */
    public function getStageName(string $stageId): ?string
    {
        $stages = $this->getAllStages();
        return $stages[$stageId] ?? null;
    }

    /**
     * Получить стадии для конкретной категории
     */
    public function getStagesByCategory(string $categoryId): array
    {
        $allStages = $this->getAllStages();
        $categoryStages = [];
        
        foreach ($allStages as $stageId => $stageName) {
            if (str_starts_with($stageId, $categoryId . ':')) {
                $categoryStages[$stageId] = $stageName;
            }
        }
        
        return $categoryStages;
    }

    /**
     * Принудительно обновить кэш стадий
     */
    public function refreshStages(): array
    {
        Cache::forget($this->cacheKey);
        return $this->getAllStages();
    }

    /**
     * Простой метод для получения всех статусов (совместимость с командой)
     */
    public function getAllStatuses(): array
    {
        $response = $this->client->getAllStatuses();
        if (isset($response['error'])) {
            return [];
        }
        
        $stages = [];
        foreach ($response as $status) {
            $stages[$status['STATUS_ID']] = $status['NAME'];
        }
        return $stages;
    }

    /**
     * Получить стадии для всех категорий сделок
     */
    public function getStagesForAllCategories(): array
    {
        $categories = $this->getDealCategories();
        $allStages = [];
        
        foreach ($categories as $category) {
            $categoryId = $category['ID'] ?? null;
            if ($categoryId) {
                $stages = $this->getStagesByCategory($categoryId);
                $allStages = array_merge($allStages, $stages);
            }
        }
        
        return $allStages;
    }

    /**
     * Получить категории сделок
     */
    public function getDealCategories(): array
    {
        $cacheKey = 'bitrix24_deal_categories';
        
        return Cache::remember($cacheKey, $this->cacheTtl, function () {
            try {
                $response = $this->client->get('crm.dealcategory.list');
                
                if (isset($response['error'])) {
                    Log::error('Ошибка получения категорий сделок', ['error' => $response['error']]);
                    return [];
                }
                
                $result = $response['result'] ?? [];
                if (is_array($result) && isset($result['items'])) {
                    return $result['items'];
                }
                
                return $result;
            } catch (\Exception $e) {
                Log::error('Исключение при получении категорий сделок', ['error' => $e->getMessage()]);
                return [];
            }
        });
    }

    /**
     * Получить стадии для конкретной категории из Bitrix24
     */
    private function getStagesForCategory(string $categoryId): array
    {
        try {
            $response = $this->client->get('crm.status.list', [
                'filter' => ['ENTITY_ID' => "DEAL_STAGE:{$categoryId}"]
            ]);
            
            if (isset($response['error'])) {
                Log::error("Ошибка получения стадий для категории {$categoryId}", ['error' => $response['error']]);
                return [];
            }
            
            $result = $response['result'] ?? [];
            if (is_array($result) && isset($result['items'])) {
                $result = $result['items'];
            }
            
            $stages = [];
            foreach ($result as $stage) {
                $stageId = $stage['STATUS_ID'] ?? null;
                $stageName = $stage['NAME'] ?? null;
                
                if ($stageId && $stageName) {
                    $stages[$stageId] = $stageName;
                }
            }
            
            return $stages;
        } catch (\Exception $e) {
            Log::error("Исключение при получении стадий для категории {$categoryId}", ['error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Получить все стадии из Bitrix24
     */
    private function fetchStagesFromBitrix(): array
    {
        $allStages = [];
        
        try {
            // Получаем все категории сделок
            $categories = $this->getDealCategories();
            
            foreach ($categories as $category) {
                $categoryId = $category['ID'] ?? null;
                if (!$categoryId) continue;
                
                // Получаем стадии для каждой категории
                $categoryStages = $this->getStagesForCategory($categoryId);
                
                // Добавляем префикс категории к ID стадии
                foreach ($categoryStages as $stageId => $stageName) {
                    $fullStageId = "C{$categoryId}:{$stageId}";
                    $allStages[$fullStageId] = $stageName;
                }
            }
            
            Log::info("Синхронизировано стадий: " . count($allStages));
            return $allStages;
            
        } catch (\Exception $e) {
            Log::error('Ошибка при получении стадий из Bitrix24', ['error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Получить стадии с их цветами для UI
     */
    public function getStagesWithColors(): array
    {
        $stages = $this->getAllStages();
        $colors = config('stage_colors', []);
        
        $result = [];
        foreach ($stages as $stageId => $stageName) {
            $color = 'secondary'; // по умолчанию
            
            foreach ($colors as $colorName => $stageIds) {
                if (in_array($stageId, $stageIds)) {
                    $color = $colorName;
                    break;
                }
            }
            
            $result[$stageId] = [
                'id' => $stageId,
                'name' => $stageName,
                'color' => $color
            ];
        }
        
        return $result;
    }

    /**
     * Проверить, нужно ли обновить кэш
     */
    public function shouldRefreshCache(): bool
    {
        return !Cache::has($this->cacheKey);
    }

    /**
     * Очистить кэш стадий
     */
    public function clearCache(): void
    {
        Cache::forget($this->cacheKey);
        Cache::forget('bitrix24_deal_categories');
    }
}
