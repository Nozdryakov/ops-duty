<?php

namespace Database\Factories;

use App\Enums\EmployeeRole;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Employee>
 */
class EmployeeFactory extends Factory
{
    protected $model = Employee::class;

    public function definition(): array
    {
        return [
            'telegram_id' => fake()->unique()->numberBetween(100_000, 999_999_999),
            'name' => fake()->name(),
            'username' => fake()->unique()->userName(),
            'role' => EmployeeRole::Employee,
            'is_active' => true,
        ];
    }

    public function admin(): static
    {
        return $this->state(['role' => EmployeeRole::Admin]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
