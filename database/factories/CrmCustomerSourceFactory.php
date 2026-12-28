<?php

namespace Database\Factories;

use App\Models\CrmCustomer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

final class CrmCustomerSourceFactory extends Factory
{
    public function definition(): array
    {
        $admin = User::factory()->state(['role' => 'administrator']);

        return ['crm_customer_id' => CrmCustomer::factory(), 'linked_by' => $admin, 'source_type' => 'in_store', 'source_id' => fake()->unique()->numberBetween(1, 1000000)];
    }
}
