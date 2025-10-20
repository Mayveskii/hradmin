<?php

use Illuminate\Support\Facades\Route;
use App\Models\SyncStatus;

Route::get('/', function () {
    return redirect('/admin');
});

Route::get('/admin/sync-status', function () {
    $status = SyncStatus::where('sync_key', 'stage_history')->first();
    
    if (!$status) {
        return response()->json([
            'status' => 'not_initialized',
            'last_sync' => null,
            'next_sync' => null,
            'drift' => 'N/A',
        ]);
    }

    return response()->json([
        'status' => $status->status,
        'last_sync' => $status->last_sync_at?->format('Y-m-d H:i:s'),
        'next_sync' => $status->next_sync_at?->format('Y-m-d H:i:s'),
        'total_records' => $status->total_records,
        'errors' => $status->errors,
        'drift' => '0%', // будет заполняться из verify-sync
    ]);
});
