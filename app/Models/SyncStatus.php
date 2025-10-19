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
        'initial_sync_completed',
        'last_deal_id',
    ];

    protected $casts = [
        'last_sync_at' => 'datetime',
        'next_sync_at' => 'datetime',
        'initial_sync_completed' => 'boolean',
    ];

    /**
     * Get the maximum deal ID from the database
     */
    public function getMaxDealId(): ?int
    {
        return \App\Models\DealStageSnapshot::max('deal_id');
    }

    /**
     * Update tracking fields after successful sync
     */
    public function updateTracking(int $processedRecords, ?int $maxDealId = null): void
    {
        $this->update([
            'total_records' => $this->total_records + $processedRecords,
            'last_deal_id' => $maxDealId ?? $this->getMaxDealId(),
            'last_sync_at' => now(),
        ]);
    }

    /**
     * Mark initial sync as completed
     */
    public function markInitialSyncCompleted(): void
    {
        $this->update([
            'initial_sync_completed' => true,
            'last_deal_id' => $this->getMaxDealId(),
        ]);
    }
}

