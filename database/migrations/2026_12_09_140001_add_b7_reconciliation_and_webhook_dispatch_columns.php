<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->timestamp('dial_started_at')
                ->nullable()
                ->after('initiation_error_code');
            $table->timestamp('b_leg_reconciled_at')
                ->nullable()
                ->after('dial_started_at');
        });

        Schema::table('webhook_events', function (Blueprint $table) {
            $table->timestamp('last_dispatched_at')
                ->nullable()
                ->after('processed_at');
            $table->string('last_error', 255)
                ->nullable()
                ->after('last_dispatched_at');
        });
    }

    public function down(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->dropColumn([
                'dial_started_at',
                'b_leg_reconciled_at',
            ]);
        });

        Schema::table('webhook_events', function (Blueprint $table) {
            $table->dropColumn([
                'last_dispatched_at',
                'last_error',
            ]);
        });
    }
};
