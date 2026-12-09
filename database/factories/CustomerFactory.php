<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Customer>
 */
class CustomerFactory extends Factory
{
    private const INDIAN_FIRST_NAMES = [
        'Aarav', 'Vivaan', 'Aditya', 'Vihaan', 'Arjun', 'Reyansh', 'Sai', 'Krishna',
        'Ishaan', 'Rohan', 'Ananya', 'Diya', 'Isha', 'Kavya', 'Meera', 'Neha',
        'Pooja', 'Priya', 'Riya', 'Sneha', 'Tanvi', 'Nikhil', 'Siddharth', 'Karthik',
    ];

    private const INDIAN_LAST_NAMES = [
        'Sharma', 'Verma', 'Patel', 'Nair', 'Iyer', 'Reddy', 'Rao', 'Kulkarni',
        'Joshi', 'Gupta', 'Menon', 'Deshmukh', 'Bhat', 'Agarwal', 'Mehta', 'Singh',
    ];

    private const INDIAN_CITIES = [
        'Bengaluru', 'Mumbai', 'Pune', 'Chennai', 'Hyderabad', 'Delhi', 'Ahmedabad', 'Kochi',
    ];

    private const TAG_POOL = [
        'inbound-web', 'referral', 'enterprise', 'sme', 'priority', 'renewal', 'demo-requested',
    ];

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $first = fake()->randomElement(self::INDIAN_FIRST_NAMES);
        $last = fake()->randomElement(self::INDIAN_LAST_NAMES);
        $num = fake()->unique()->numberBetween(100000, 999999);

        return [
            'branch_id' => Branch::factory(),
            'name' => "{$first} {$last}",
            'phone' => "+919000{$num}",
            'email' => strtolower("{$first}.{$last}.{$num}@example.in"),
            'city' => fake()->randomElement(self::INDIAN_CITIES),
            'tags' => fake()->randomElements(self::TAG_POOL, fake()->numberBetween(1, 2)),
        ];
    }
}
