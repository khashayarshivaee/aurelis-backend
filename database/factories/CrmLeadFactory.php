<?php

namespace Database\Factories;

use App\Models\CrmCustomer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

final class CrmLeadFactory extends Factory
{
    public function definition(): array
    {
        return [
            'title' => fake()->words(3, true),
            'crm_customer_id' => CrmCustomer::factory(),
            'assigned_to' => User::factory()->state(['role' => 'administrator']),
            'created_by' => fn (array $attributes) => $attributes['assigned_to'],
            'updated_by' => fn (array $attributes) => $attributes['created_by'],
            'client_id' => fake()->uuid(),
            'creation_fingerprint' => hash('sha256', fake()->uuid()),
        ];
    }
}
