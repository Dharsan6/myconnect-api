<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recordings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('call_id')->constrained('calls')->cascadeOnDelete();
            $table->string('storage_key', 512);
            $table->unsignedInteger('duration')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['branch_id', 'call_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recordings');
    }
};
