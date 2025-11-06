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
        'city',
        'uf_crm_selected',
        'vacancy_title',
        'interview_completed',
        'interview_result',
        'candidate_name',
        'candidate_age',
        'candidate_profession',
        'candidate_experience',
        'candidate_skills',
        'customer_name',
        'date_create',
        'date_modify',
    ];

    protected $casts = [
        'changed_at' => 'datetime',
        'synced_at' => 'datetime',
        'date_create' => 'datetime',
        'date_modify' => 'datetime',
        'interview_completed' => 'boolean',
    ];
}

