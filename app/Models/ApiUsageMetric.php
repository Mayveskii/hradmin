<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiUsageMetric extends Model
{
    public $timestamps = false;
    
    protected $fillable = [
        'method',
        'endpoint',
        'duration_ms',
        'status_code',
        'is_error',
        'error_message',
        'created_at',
    ];
    
    protected $casts = [
        'is_error' => 'boolean',
        'created_at' => 'datetime',
    ];
}
