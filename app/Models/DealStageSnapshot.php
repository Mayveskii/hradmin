<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DealStageSnapshot extends Model
{
    public $timestamps = false;
    
    protected $fillable = [
        'deal_id',
        'stage_id',
        'stage_name',
        'changed_at',
        'synced_at',
        'deal_title',
        'deal_phone',
        'deal_email',
        'assigned_by_id',
        'assigned_by_name',
        'category_id',
        'source_description',
        'source_id',
    ];

    protected $casts = [
        'changed_at' => 'datetime',
        'synced_at' => 'datetime',
    ];
}

