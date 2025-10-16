<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class Bitrix24Client
{
    public function __construct(
        private readonly string $baseUrl = '',
        private readonly string $token = '',
    ) {
        $this->baseUrl = $this->baseUrl ?: config('services.bitrix24.base_url', env('B24_BASE_URL', ''));
        $this->token = $this->token ?: config('services.bitrix24.token', env('B24_TOKEN', ''));
    }

    public function get(string $method, array $params = []): array
    {
        $url = rtrim($this->baseUrl, '/') . '/' . ltrim($method, '/');
        $query = array_merge(['auth' => $this->token], $params);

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
        return $this->get('crm.stagehistory.list.json', [
            'filter' => ['OWNER_ID' => $dealId, 'OWNER_TYPE_ID' => 2],
            'start' => $start,
        ]);
    }
}


