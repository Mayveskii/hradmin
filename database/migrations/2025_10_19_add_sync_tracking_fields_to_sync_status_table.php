<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('sync_status', function (Blueprint $table) {
            $table->boolean('initial_sync_completed')->default(false)->after('status');
            $table->integer('last_deal_id')->nullable()->after('initial_sync_completed');
            $table->timestamp('last_sync_at')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sync_status', function (Blueprint $table) {
            $table->dropColumn(['initial_sync_completed', 'last_deal_id']);
        });
    }
};
