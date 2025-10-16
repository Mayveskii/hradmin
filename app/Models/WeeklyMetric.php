<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WeeklyMetric extends Model
{
    protected $table = 'mv_weekly_metrics';
    public $timestamps = false;
    public $incrementing = false;
    protected $primaryKey = 'row_key';
    protected $keyType = 'string';
    protected $guarded = [];
}


