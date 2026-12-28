<?php

namespace Database\Seeders;

use App\Models\CrmCustomerSource;
use Illuminate\Database\Seeder;

final class CrmCustomerSourceSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('local', 'testing')) {
            CrmCustomerSource::factory()->count(5)->create();
        }
    }
}
