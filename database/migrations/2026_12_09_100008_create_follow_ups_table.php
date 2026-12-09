<?php

use App\Enums\FollowUpQueue;
use App\Enums\FollowUpReason;
use App\Enums\FollowUpStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('follow_ups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('queue', array_column(FollowUpQueue::cases(), 'value'))->nullable();
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('callback_phone', 20)->nullable();
            $table->timestamp('due_at');
            $table->enum('status', array_column(FollowUpStatus::cases(), 'value'))
                ->default(FollowUpStatus::Scheduled->value);
            $table->enum('reason', array_column(FollowUpReason::cases(), 'value'))
                ->default(FollowUpReason::Scheduled->value);
            $table->text('notes')->nullable();
            $table->foreignId('source_call_id')->nullable()->unique()->constrained('calls')->nullOnDelete();
            $table->timestamps();

            $table->index(['assigned_to', 'due_at']);
            $table->index(['assigned_to', 'status']);
            $table->index(['branch_id', 'due_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('follow_ups');
    }
};
