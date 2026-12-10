<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_active')
                ->default(true)
                ->after('availability');
        });

        Schema::table('calls', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
            $table->dropForeign(['employee_id']);

            $table->unsignedBigInteger('branch_id')->nullable()->change();
            $table->unsignedBigInteger('employee_id')->nullable()->change();

            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
            $table->foreign('employee_id')->references('id')->on('users')->nullOnDelete();

            $table->string('provider_inbound_call_uuid', 100)
                ->nullable()
                ->unique()
                ->after('provider_request_uuid');
            $table->unsignedSmallInteger('ivr_attempts')
                ->default(0)
                ->after('initiation_attempts');
            $table->timestamp('missed_call_processed_at')
                ->nullable()
                ->after('b_leg_reconciled_at');
        });

        Schema::table('follow_ups', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
            $table->unsignedBigInteger('branch_id')->nullable()->change();
            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
        });

        Schema::table('interactions', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
            $table->unsignedBigInteger('branch_id')->nullable()->change();
            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('interactions', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
            $table->unsignedBigInteger('branch_id')->nullable(false)->change();
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
        });

        Schema::table('follow_ups', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
            $table->unsignedBigInteger('branch_id')->nullable(false)->change();
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
        });

        Schema::table('calls', function (Blueprint $table) {
            $table->dropUnique(['provider_inbound_call_uuid']);
            $table->dropColumn([
                'provider_inbound_call_uuid',
                'ivr_attempts',
                'missed_call_processed_at',
            ]);

            $table->dropForeign(['branch_id']);
            $table->dropForeign(['employee_id']);

            $table->unsignedBigInteger('branch_id')->nullable(false)->change();
            $table->unsignedBigInteger('employee_id')->nullable(false)->change();

            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
            $table->foreign('employee_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }
};
