<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DealStageSnapshot extends Model
{
    public $timestamps = false;
    
    protected $fillable = [
        'deal_id',
        'stage_id',
        'changed_at',
        'synced_at',
    ];

    protected $casts = [
        'changed_at' => 'datetime',
        'synced_at' => 'datetime',
    ];
}

