<?php

use App\Enums\LeadStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('status', array_column(LeadStatus::cases(), 'value'))
                ->default(LeadStatus::New->value);
            $table->string('next_action')->nullable();
            $table->timestamp('next_action_at')->nullable();
            $table->string('source')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('last_contacted_at')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'assigned_to', 'status']);
            $table->index(['assigned_to', 'next_action_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leads');
    }
};
