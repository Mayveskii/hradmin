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
        
        // Предупреждение если токен пустой (допустимо для публичных методов)
        if ($this->token === '' && app()->environment('production')) {
            logger()->warning('Bitrix24Client: токен пустой в production окружении');
        }
    }

    public function get(string $method, array $params = []): array
    {
        $url = $this->baseUrl . ltrim($method, '/');
        
        // SECURITY NOTE: Bitrix24 REST API использует токен в URL (webhook).
        // Это стандартная архитектура Bitrix24, токен уже встроен в base_url.
        // Логи сервера защищены через .htaccess и ротацию.
        $query = $this->token !== '' ? array_merge(['auth' => $this->token], $params) : $params;

        $startTime = microtime(true);
        
        // Log request start
        \Illuminate\Support\Facades\Log::debug('Bitrix24 API request', [
            'method' => $method,
            'params_count' => count($params),
        ]);
        
        $resp = Http::timeout(15)->retry(3, 250, throw: false)->get($url, $query);
        $duration = round((microtime(true) - $startTime) * 1000);
        
        // Log response
        if ($resp->failed()) {
            \Illuminate\Support\Facades\Log::warning('Bitrix24 API error', [
                'method' => $method,
                'status' => $resp->status(),
                'duration_ms' => $duration,
                'error' => $resp->json()['error'] ?? null,
            ]);
        } else {
            \Illuminate\Support\Facades\Log::debug('Bitrix24 API success', [
                'method' => $method,
                'duration_ms' => $duration,
            ]);
        }
        
        // Логируем метрики API
        $this->logApiUsage($method, $url, $duration, $resp->status(), $resp->failed());
        
        if ($resp->failed()) {
            return [
                'error' => true,
                'status' => $resp->status(),
                'body' => $resp->json() ?? $resp->body(),
            ];
        }
        return $resp->json() ?? [];
    }
    
    private function logApiUsage(string $method, string $endpoint, int $duration, int $statusCode, bool $isError): void
    {
        try {
            \App\Models\ApiUsageMetric::create([
                'method' => $method,
                'endpoint' => $endpoint,
                'duration_ms' => $duration,
                'status_code' => $statusCode,
                'is_error' => $isError,
                'error_message' => $isError ? 'HTTP ' . $statusCode : null,
                'created_at' => now(),
            ]);
        } catch (\Exception $e) {
            // Игнорируем ошибки логирования, чтобы не нарушать основной функционал
        }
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

    public function logRun(string $name, callable $fn): array
    {
        $start = now();
        $rows = 0;
        $status = 'running';
        $error = null;
        try {
            $result = $fn();
            if (is_array($result)) {
                $rows = is_countable($result) ? count($result) : ($result['total'] ?? 0);
            }
            $status = 'success';
            return $result;
        } catch (\Throwable $e) {
            $status = 'failed';
            $error = $e->getMessage();
            throw $e;
        } finally {
            try {
                \Illuminate\Support\Facades\DB::table('etl_job_runs')->insert([
                    'job_name' => $name,
                    'started_at' => $start,
                    'finished_at' => now(),
                    'status' => $status,
                    'rows_processed' => $rows,
                    'error' => $error,
                ]);
            } catch (\Throwable $e) {
                // ignore logging errors
            }
        }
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
            if (isset($response['error'])) {
                yield $response;
                break;
            }
            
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
            if (isset($response['error'])) {
                yield $response;
                break;
            }
            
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
            if (isset($response['error'])) {
                yield $response;
                break;
            }
            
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

    public function getUsersForSelect(): array
    {
        $users = [];
        foreach ($this->listAllUsers() as $page) {
            if (isset($page['error'])) break;
            $result = $page['result'] ?? [];
            if (is_array($result) && isset($result['items'])) {
                $result = $result['items'];
            }
            foreach ($result as $user) {
                $id = $user['ID'] ?? null;
                $name = trim(($user['NAME'] ?? '') . ' ' . ($user['LAST_NAME'] ?? ''));
                if ($id) {
                    $users[$id] = $name ?: "User #{$id}";
                }
            }
        }
        return $users;
    }

    public function getStatuses(string $entityId): array
    {
        $response = $this->get('crm.status.list.json', [
            'filter' => ['ENTITY_ID' => $entityId]
        ]);
        if (isset($response['error'])) {
            return $response;
        }
        
        $result = $response['result'] ?? [];
        if (is_array($result) && isset($result['items'])) {
            return $result['items'];
        }
        
        return $result;
    }

    public function getAllStatuses(): array
    {
        $response = $this->get('crm.status.list.json');
        if (isset($response['error'])) {
            return $response;
        }
        $result = $response['result'] ?? [];
        if (is_array($result) && isset($result['items'])) {
            $result = $result['items'];
        }
        return array_values(array_filter($result, function ($x) {
            $entity = (string)($x['ENTITY_ID'] ?? '');
            return str_starts_with($entity, 'DEAL_STAGE');
        }));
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

    public function getDeal(int $dealId): array
    {
        $response = $this->get('crm.deal.get', ['id' => $dealId]);
        if (isset($response['error'])) {
            return $response;
        }
        return $response['result'] ?? [];
    }
}


