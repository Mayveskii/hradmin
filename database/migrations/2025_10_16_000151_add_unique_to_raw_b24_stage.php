<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Добавляем уникальный индекс, если его ещё нет
        DB::unprepared("CREATE UNIQUE INDEX IF NOT EXISTS ux_raw_b24_stage_did_sid_ts ON raw_b24_stage(deal_id, stage_id, changed_at)");
    }

    public function down(): void
    {
        DB::unprepared("DROP INDEX IF EXISTS ux_raw_b24_stage_did_sid_ts");
    }
};


