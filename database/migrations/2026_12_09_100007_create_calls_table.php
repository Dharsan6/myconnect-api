<?php

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\Disposition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->unsignedBigInteger('follow_up_id')->nullable()->index();
            $table->enum('direction', array_column(CallDirection::cases(), 'value'));
            $table->enum('status', array_column(CallStatus::cases(), 'value'));
            $table->string('client_request_id', 64)->nullable();
            $table->string('employee_leg_uuid', 100)->nullable()->index();
            $table->string('customer_leg_uuid', 100)->nullable()->index();
            $table->string('counterparty_phone', 20)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->boolean('disposition_required')->default(false);
            $table->enum('disposition', array_column(Disposition::cases(), 'value'))->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('disposition_saved_at')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'client_request_id']);
            $table->index(['employee_id', 'disposition_required']);
            $table->index(['branch_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calls');
    }
};
