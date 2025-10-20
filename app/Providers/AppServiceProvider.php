<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Cache;
use App\Services\Bitrix24Client;
use Filament\Support\Facades\FilamentView;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Warm-up Bitrix statuses cache on boot if desired and USE_ETL=false
        if (config('services.bitrix24.base_url') && (bool) env('USE_ETL', false) === false) {
            Cache::remember('b24:statuses:v1', now()->addMinutes((int) env('B24_STATUS_TTL_MIN', 15)), function () {
                $client = new Bitrix24Client();
                $all = $client->getAllStatuses();
                if (!is_array($all)) {
                    return [];
                }
                // Normalize to map code => name for quick lookup
                $map = [];
                foreach ($all as $x) {
                    $code = $x['STATUS_ID'] ?? ($x['ID'] ?? null);
                    $name = $x['NAME'] ?? ($x['VALUE'] ?? '');
                    if ($code) {
                        $map[(string) $code] = (string) $name;
                    }
                }
                return $map;
            });
        }

        // Favicons into Filament head
        FilamentView::registerRenderHook('panels::head.start', function () {
            return view('favicons');
        });
    }
}
