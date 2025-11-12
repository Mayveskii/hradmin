<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            // =====================================================================
            // ДОБАВЛЯЕМ ПОЛЕ ДЛЯ СОХРАНЕНИЯ ФАКТА СОБЕСЕДОВАНИЯ С ЗАКАЗЧИКОМ
            // =====================================================================
            // client_interview_completed - было ли собеседование кандидата с заказчиком
            // Отличается от interview_completed (это интервью с рекрутером)
            // =====================================================================
            $table->boolean('client_interview_completed')->default(false)->after('interview_completed');
        });
    }

    public function down(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            $table->dropColumn('client_interview_completed');
        });
    }
};

