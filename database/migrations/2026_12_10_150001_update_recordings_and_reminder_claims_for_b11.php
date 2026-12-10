<?php

use App\Enums\RecordingStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('follow_ups', function (Blueprint $table) {
            $table->timestamp('due_reminder_claimed_at')
                ->nullable()
                ->after('due_reminder_sent_at');
        });

        Schema::table('calls', function (Blueprint $table) {
            $table->timestamp('pending_reminder_claimed_at')
                ->nullable()
                ->after('last_pending_reminder_at');
        });

        Schema::table('recordings', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
            $table->unsignedBigInteger('branch_id')->nullable()->change();
            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();

            $table->string('storage_key', 512)->nullable()->change();

            $table->string('provider_recording_id', 100)
                ->nullable()
                ->unique()
                ->after('call_id');
            $table->string('status', 32)
                ->default(RecordingStatus::Pending->value)
                ->after('storage_key');
            $table->string('file_format', 16)
                ->default('mp3')
                ->after('status');
            $table->string('mime_type', 64)
                ->nullable()
                ->after('file_format');
            $table->unsignedBigInteger('size_bytes')
                ->nullable()
                ->after('mime_type');
            $table->string('failure_reason', 255)
                ->nullable()
                ->after('size_bytes');
            $table->timestamp('stored_at')
                ->nullable()
                ->after('duration');
            $table->timestamp('updated_at')
                ->nullable()
                ->after('created_at');

            $table->index(['status', 'created_at'], 'recordings_status_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('recordings', function (Blueprint $table) {
            $table->dropIndex('recordings_status_created_idx');
            $table->dropUnique(['provider_recording_id']);
            $table->dropColumn([
                'provider_recording_id',
                'status',
                'file_format',
                'mime_type',
                'size_bytes',
                'failure_reason',
                'stored_at',
                'updated_at',
            ]);

            $table->string('storage_key', 512)->nullable(false)->change();

            $table->dropForeign(['branch_id']);
            $table->unsignedBigInteger('branch_id')->nullable(false)->change();
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
        });

        Schema::table('calls', function (Blueprint $table) {
            $table->dropColumn('pending_reminder_claimed_at');
        });

        Schema::table('follow_ups', function (Blueprint $table) {
            $table->dropColumn('due_reminder_claimed_at');
        });
    }
};
