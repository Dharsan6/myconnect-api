<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('follow_ups', function (Blueprint $table) {
            $table->timestamp('completed_at')->nullable()->after('notes');
            $table->index(['assigned_to', 'status', 'completed_at'], 'follow_ups_assigned_status_completed_idx');
        });
    }

    public function down(): void
    {
        Schema::table('follow_ups', function (Blueprint $table) {
            $table->dropIndex('follow_ups_assigned_status_completed_idx');
            $table->dropColumn('completed_at');
        });
    }
};
