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
        'vacancy_title',
        'candidate_name',
        'candidate_age',
        'candidate_profession',
        'candidate_experience',
        'candidate_skills',
        'customer_name',
    ];

    protected $casts = [
        'changed_at' => 'datetime',
        'synced_at' => 'datetime',
    ];
}

