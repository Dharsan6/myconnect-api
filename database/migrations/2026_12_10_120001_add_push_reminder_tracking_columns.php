<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('follow_ups', function (Blueprint $table) {
            $table->timestamp('due_reminder_sent_at')
                ->nullable()
                ->after('completed_at');

            $table->index(['due_at', 'due_reminder_sent_at'], 'follow_ups_due_reminder_idx');
        });

        Schema::table('calls', function (Blueprint $table) {
            $table->timestamp('pending_outcome_pushed_at')
                ->nullable()
                ->after('disposition_saved_at');
            $table->unsignedTinyInteger('pending_reminder_count')
                ->default(0)
                ->after('pending_outcome_pushed_at');
            $table->timestamp('last_pending_reminder_at')
                ->nullable()
                ->after('pending_reminder_count');

            $table->index(
                ['disposition_required', 'disposition_saved_at', 'pending_reminder_count'],
                'calls_pending_reminder_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->dropIndex('calls_pending_reminder_idx');
            $table->dropColumn([
                'pending_outcome_pushed_at',
                'pending_reminder_count',
                'last_pending_reminder_at',
            ]);
        });

        Schema::table('follow_ups', function (Blueprint $table) {
            $table->dropIndex('follow_ups_due_reminder_idx');
            $table->dropColumn('due_reminder_sent_at');
        });
    }
};
