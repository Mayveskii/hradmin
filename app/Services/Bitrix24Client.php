<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class Bitrix24Client
{
    private string $baseUrl;
    private string $token;

    public function __construct(?string $baseUrl = null, ?string $token = null)
    {
        $this->baseUrl = rtrim($baseUrl ?? config('services.bitrix24.base_url', env('B24_BASE_URL', '')), '/') . '/';
        $this->token = (string) ($token ?? config('services.bitrix24.token', env('B24_TOKEN', '')));
    }

    public function get(string $method, array $params = []): array
    {
        $url = $this->baseUrl . ltrim($method, '/');
        $query = $this->token !== '' ? array_merge(['auth' => $this->token], $params) : $params;

        $resp = Http::retry(3, 200)->get($url, $query)->throw();
        return $resp->json() ?? [];
    }

    // Backfill примеры: сделки и история стадий
    public function listDeals(array $filter = [], int $start = 0): array
    {
        return $this->get('crm.deal.list.json', [
            'filter' => $filter,
            'start' => $start,
            'select' => ['ID','TITLE','ASSIGNED_BY_ID','STAGE_ID','CATEGORY_ID','UF_*','DATE_CREATE','DATE_MODIFY'],
        ]);
    }

    public function listStageHistory(int $dealId, int $start = 0): array
    {
        // entityTypeId=2 (deals) per Bitrix API; фильтр только по OWNER_ID.
        return $this->get('crm.stagehistory.list.json', [
            'entityTypeId' => 2,
            'filter' => [
                'OWNER_ID' => $dealId,
            ],
            'start' => $start,
        ]);
    }

    public function callBatch(array $calls): array
    {
        // $calls = [ 'c1' => ['method' => 'crm.deal.list', 'params' => [...]], ...]
        $cmd = [];
        foreach ($calls as $k => $c) {
            $m = $c['method'] ?? '';
            $p = $c['params'] ?? [];
            $query = http_build_query($p);
            $cmd[$k] = $m . '?' . $query;
        }
        return $this->get('batch.json', ['cmd' => $cmd]);
    }

    public function listAllDeals(array $filter = [], int $pageSize = 50): \Generator
    {
        $start = 0;
        do {
            $response = $this->get('crm.deal.list.json', [
                'filter' => $filter,
                'start' => $start,
                'select' => ['ID','TITLE','ASSIGNED_BY_ID','STAGE_ID','CATEGORY_ID','UF_*','DATE_CREATE','DATE_MODIFY'],
            ]);
            
            $result = $response['result'] ?? [];
            if (is_array($result) && isset($result['items'])) {
                $result = $result['items'];
            }
            
            if (empty($result)) {
                break;
            }
            
            yield $response;
            $start += $pageSize;
            
            // Check if there's a next page
            if (isset($response['next']) && $response['next'] > 0) {
                $start = $response['next'];
            } elseif (count($result) < $pageSize) {
                break; // Last page
            }
        } while (true);
    }

    public function listAllStageHistory(array $filter = [], int $pageSize = 50): \Generator
    {
        $start = 0;
        do {
            // Force entityTypeId=2 (deals). Merge with custom filter if provided
            $params = [
                'entityTypeId' => 2,
                'filter' => $filter,
                'start' => $start,
                // select multiple possible keys to be safe across B24 builds
                'select' => [
                    'OWNER_ID','ENTITY_ID','DEAL_ID',
                    'STAGE_ID','STATUS_ID',
                    'CREATED_TIME','CREATED_DATE','MODIFY_TIME'
                ],
            ];

            $response = $this->get('crm.stagehistory.list.json', $params);
            
            $result = $response['result'] ?? [];
            if (is_array($result) && isset($result['items'])) {
                $result = $result['items'];
            }
            
            if (empty($result)) {
                break;
            }
            
            // Normalize items inside the response for downstream consumers that might rely on keys
            $normalized = $result;
            foreach ($normalized as &$it) {
                $it['__deal_id'] = $it['OWNER_ID'] ?? ($it['ENTITY_ID'] ?? ($it['DEAL_ID'] ?? null));
                $it['__stage_id'] = $it['STAGE_ID'] ?? ($it['STATUS_ID'] ?? null);
                $it['__ts'] = $it['CREATED_TIME'] ?? ($it['CREATED_DATE'] ?? ($it['MODIFY_TIME'] ?? null));
            }
            unset($it);

            // Return same envelope but with normalized helper fields for convenience
            $response['result'] = $normalized;
            yield $response;
            $start += $pageSize;
            
            // Check if there's a next page
            if (isset($response['next']) && $response['next'] > 0) {
                $start = $response['next'];
            } elseif (count($result) < $pageSize) {
                break; // Last page
            }
        } while (true);
    }

    public function listAllUsers(int $pageSize = 50): \Generator
    {
        $start = 0;
        do {
            $response = $this->get('user.get.json', [
                'start' => $start,
            ]);
            
            $result = $response['result'] ?? [];
            if (is_array($result) && isset($result['items'])) {
                $result = $result['items'];
            }
            
            if (empty($result)) {
                break;
            }
            
            yield $response;
            $start += $pageSize;
            
            // Check if there's a next page
            if (isset($response['next']) && $response['next'] > 0) {
                $start = $response['next'];
            } elseif (count($result) < $pageSize) {
                break; // Last page
            }
        } while (true);
    }

    public function getStatuses(string $entityId): array
    {
        $response = $this->get('crm.status.list.json', [
            'filter' => ['ENTITY_ID' => $entityId]
        ]);
        
        $result = $response['result'] ?? [];
        if (is_array($result) && isset($result['items'])) {
            return $result['items'];
        }
        
        return $result;
    }

    public function getDealCategories(): array
    {
        $response = $this->get('crm.dealcategory.list.json');
        
        $result = $response['result'] ?? [];
        if (is_array($result) && isset($result['items'])) {
            return $result['items'];
        }
        
        return $result;
    }
}


