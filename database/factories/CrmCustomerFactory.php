<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

final class CrmCustomerFactory extends Factory
{
    public function definition(): array
    {
        $admin = User::factory()->state(['role' => 'administrator']);

        return ['display_name' => fake()->name(), 'creation_source' => 'manual', 'created_by' => $admin, 'updated_by' => fn (array $attributes) => $attributes['created_by']];
    }
}
