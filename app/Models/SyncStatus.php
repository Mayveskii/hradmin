<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyncStatus extends Model
{
    protected $table = 'sync_status';
    
    protected $fillable = [
        'sync_key',
        'last_sync_at',
        'next_sync_at',
        'status',
        'total_records',
        'errors',
    ];

    protected $casts = [
        'last_sync_at' => 'datetime',
        'next_sync_at' => 'datetime',
    ];
}

