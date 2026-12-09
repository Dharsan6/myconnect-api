<?php

use App\Enums\Availability;
use App\Enums\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', array_column(Role::cases(), 'value'))
                ->default(Role::Employee->value)
                ->after('id');
            $table->foreignId('branch_id')
                ->nullable()
                ->after('role')
                ->constrained('branches')
                ->nullOnDelete();
            $table->foreignId('team_id')
                ->nullable()
                ->after('branch_id')
                ->constrained('teams')
                ->nullOnDelete();
            $table->string('employee_code', 64)->nullable()->unique()->after('email');
            $table->string('password')->nullable()->change();
            $table->string('extension', 20)->nullable()->unique()->after('password');
            $table->string('registered_phone', 20)->nullable()->after('extension');
            $table->enum('availability', array_column(Availability::cases(), 'value'))
                ->default(Availability::Unavailable->value)
                ->after('registered_phone');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('team_id');
            $table->dropConstrainedForeignId('branch_id');
            $table->dropUnique(['employee_code']);
            $table->dropUnique(['extension']);
            $table->dropColumn([
                'role',
                'employee_code',
                'extension',
                'registered_phone',
                'availability',
            ]);
            $table->string('password')->nullable(false)->change();
        });
    }
};
