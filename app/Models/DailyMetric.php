<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyMetric extends Model
{
    protected $table = 'mv_daily_metrics';
    public $timestamps = false;
    public $incrementing = false;
    protected $primaryKey = 'row_key';
    protected $keyType = 'string';
    protected $guarded = [];
}


