<?php

namespace Database\Seeders;

use App\Enums\Availability;
use App\Enums\LeadStatus;
use App\Enums\Role;
use App\Models\ActivationCode;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DemoSeeder extends Seeder
{
    /**
     * Seed synthetic MY CONNECT demo data for local development and testing.
     */
    public function run(): void
    {
        $printedCodes = [];

        DB::transaction(function () use (&$printedCodes): void {
            User::factory()->superAdmin()->create([
                'name' => 'Org Super Admin',
                'email' => 'superadmin@myconnect.test',
                'employee_code' => 'SA001',
                'extension' => '000',
                'registered_phone' => config('myconnect.demo_phones.super_admin'),
                'availability' => Availability::Unavailable,
            ]);

            $branchesConfig = [
                [
                    'name' => 'Bengaluru South',
                    'code' => 'BLR',
                    'city' => 'Bengaluru',
                    'team_name' => 'Bengaluru Alpha Team',
                    'admin' => [
                        'name' => 'Raghavendra Rao',
                        'email' => 'admin.blr@myconnect.test',
                        'employee_code' => 'BA100',
                        'extension' => '100',
                        'phone' => config('myconnect.demo_phones.branch_admin_1'),
                    ],
                    'leader' => [
                        'name' => 'Kavitha Menon',
                        'email' => 'leader.blr@myconnect.test',
                        'employee_code' => 'TL110',
                        'extension' => '110',
                        'phone' => config('myconnect.demo_phones.team_leader_1'),
                    ],
                    'employees' => [
                        [
                            'name' => 'Aarav Kulkarni',
                            'email' => 'emp101@myconnect.test',
                            'employee_code' => 'EMP101',
                            'extension' => '101',
                            'phone' => config('myconnect.demo_phones.101'),
                        ],
                        [
                            'name' => 'Priya Nair',
                            'email' => 'emp102@myconnect.test',
                            'employee_code' => 'EMP102',
                            'extension' => '102',
                            'phone' => config('myconnect.demo_phones.102'),
                        ],
                    ],
                ],
                [
                    'name' => 'Mumbai West',
                    'code' => 'MUM',
                    'city' => 'Mumbai',
                    'team_name' => 'Mumbai Bravo Team',
                    'admin' => [
                        'name' => 'Siddharth Deshmukh',
                        'email' => 'admin.mum@myconnect.test',
                        'employee_code' => 'BA200',
                        'extension' => '200',
                        'phone' => config('myconnect.demo_phones.branch_admin_2'),
                    ],
                    'leader' => [
                        'name' => 'Neha Joshi',
                        'email' => 'leader.mum@myconnect.test',
                        'employee_code' => 'TL210',
                        'extension' => '210',
                        'phone' => config('myconnect.demo_phones.team_leader_2'),
                    ],
                    'employees' => [
                        [
                            'name' => 'Rohan Mehta',
                            'email' => 'emp201@myconnect.test',
                            'employee_code' => 'EMP201',
                            'extension' => '201',
                            'phone' => config('myconnect.demo_phones.201'),
                        ],
                        [
                            'name' => 'Ananya Verma',
                            'email' => 'emp202@myconnect.test',
                            'employee_code' => 'EMP202',
                            'extension' => '202',
                            'phone' => config('myconnect.demo_phones.202'),
                        ],
                    ],
                ],
            ];

            $leadStatuses = LeadStatus::cases();
            $statusCount = count($leadStatuses);

            foreach ($branchesConfig as $branchData) {
                $branch = Branch::factory()->create([
                    'name' => $branchData['name'],
                    'code' => $branchData['code'],
                    'city' => $branchData['city'],
                ]);

                $team = Team::factory()->create([
                    'branch_id' => $branch->id,
                    'name' => $branchData['team_name'],
                ]);

                User::factory()->branchAdmin()->create([
                    'branch_id' => $branch->id,
                    'name' => $branchData['admin']['name'],
                    'email' => $branchData['admin']['email'],
                    'employee_code' => $branchData['admin']['employee_code'],
                    'extension' => $branchData['admin']['extension'],
                    'registered_phone' => $branchData['admin']['phone'],
                ]);

                User::factory()->teamLeader()->create([
                    'branch_id' => $branch->id,
                    'team_id' => $team->id,
                    'name' => $branchData['leader']['name'],
                    'email' => $branchData['leader']['email'],
                    'employee_code' => $branchData['leader']['employee_code'],
                    'extension' => $branchData['leader']['extension'],
                    'registered_phone' => $branchData['leader']['phone'],
                ]);

                $branchEmployees = [];

                foreach ($branchData['employees'] as $empData) {
                    $employee = User::factory()->employee()->unactivated()->create([
                        'branch_id' => $branch->id,
                        'team_id' => $team->id,
                        'name' => $empData['name'],
                        'email' => $empData['email'],
                        'employee_code' => $empData['employee_code'],
                        'extension' => $empData['extension'],
                        'registered_phone' => $empData['phone'],
                        'availability' => Availability::Unavailable,
                    ]);

                    $plainCode = Str::upper(Str::random(8));

                    ActivationCode::create([
                        'user_id' => $employee->id,
                        'code_hash' => Hash::make($plainCode),
                        'expires_at' => now()->addHours(72),
                        'used_at' => null,
                    ]);

                    $printedCodes[] = [
                        $branch->code,
                        $employee->employee_code,
                        $employee->email,
                        $employee->extension,
                        $plainCode,
                    ];

                    $branchEmployees[] = $employee;
                }

                $customers = Customer::factory()
                    ->count(20)
                    ->create([
                        'branch_id' => $branch->id,
                        'city' => $branchData['city'],
                    ]);

                foreach ($customers as $index => $customer) {
                    $assignedEmployee = $branchEmployees[$index % count($branchEmployees)];
                    $status = $leadStatuses[$index % $statusCount];

                    Lead::factory()->create([
                        'branch_id' => $branch->id,
                        'customer_id' => $customer->id,
                        'assigned_to' => $assignedEmployee->id,
                        'status' => $status,
                    ]);
                }
            }
        });

        if (app()->environment('local') && $this->command !== null) {
            $this->command->info('Demo employee activation codes (local only, valid for 72 hours):');
            $this->command->table(
                ['Branch', 'Code', 'Email', 'Extension', 'Activation Code'],
                $printedCodes,
            );
        }
    }
}
