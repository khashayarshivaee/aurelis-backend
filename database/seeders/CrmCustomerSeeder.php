<?php

namespace Database\Seeders;

use App\Models\CrmCustomer;
use Illuminate\Database\Seeder;

final class CrmCustomerSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('local', 'testing')) {
            CrmCustomer::factory()->count(5)->create();
        }
    }
}
