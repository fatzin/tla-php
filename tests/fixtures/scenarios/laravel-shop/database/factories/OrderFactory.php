<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<\App\Models\Order> */
class OrderFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'status' => 'new',
            'total_cents' => fake()->numberBetween(100, 10000),
        ];
    }

    public function paid(): static
    {
        return $this->state(['status' => 'paid']);
    }
}
