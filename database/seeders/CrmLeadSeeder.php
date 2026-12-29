<?php

namespace Database\Seeders;

use App\Models\CrmLead;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class CrmLeadSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('local', 'testing')) {
            DB::transaction(function (): void {
                CrmLead::factory()->count(5)->create()->each(fn (CrmLead $lead) => $lead->recordStage(null));
            });
        }
    }
}
