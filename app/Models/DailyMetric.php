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
    protected $appends = ['row_key'];
    protected $guarded = [];

    public function getRowKeyAttribute(): string
    {
        $date = (string) ($this->attributes['report_date'] ?? '');
        $stage = (string) ($this->attributes['unified_stage'] ?? '');
        return $date . '|' . $stage;
    }
}


