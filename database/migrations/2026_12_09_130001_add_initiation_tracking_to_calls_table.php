<?php

use App\Enums\CallInitiationState;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->string('provider_request_uuid', 100)
                ->nullable()
                ->after('client_request_id')
                ->index();
            $table->string('initiation_state', 32)
                ->default(CallInitiationState::Pending->value)
                ->after('customer_leg_uuid')
                ->index();
            $table->timestamp('initiation_claimed_at')
                ->nullable()
                ->after('initiation_state');
            $table->unsignedSmallInteger('initiation_attempts')
                ->default(0)
                ->after('initiation_claimed_at');
            $table->string('initiation_error_code', 64)
                ->nullable()
                ->after('initiation_attempts');
        });
    }

    public function down(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->dropIndex(['provider_request_uuid']);
            $table->dropIndex(['initiation_state']);
            $table->dropColumn([
                'provider_request_uuid',
                'initiation_state',
                'initiation_claimed_at',
                'initiation_attempts',
                'initiation_error_code',
            ]);
        });
    }
};
