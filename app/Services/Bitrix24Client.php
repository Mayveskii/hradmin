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
        // entityTypeId=2 (deals) per Bitrix API; keep OWNER_* for compat.
        return $this->get('crm.stagehistory.list.json', [
            'entityTypeId' => 2,
            'filter' => [
                'OWNER_ID' => $dealId,
                'OWNER_TYPE_ID' => 2,
            ],
            'start' => $start,
        ]);
    }
}


