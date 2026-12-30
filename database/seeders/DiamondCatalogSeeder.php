<?php

namespace Database\Seeders;

use App\Models\DiamondShape;
use App\Models\DiamondWeight;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class DiamondCatalogSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $weights = [];
            foreach ([10, 15, 20, 25, 30, 40, 50, 70, 80, 90, 100] as $index => $value) {
                $weights[] = DiamondWeight::firstOrCreate(['carat_hundredths' => $value], ['sort_order' => $index + 1])->id;
            }
            foreach (['Round', 'Pear', 'Marquise', 'Oval', 'Cushion', 'Emerald'] as $index => $name) {
                $shape = DiamondShape::firstOrCreate(['slug' => strtolower($name)], ['name' => $name, 'sort_order' => $index + 1]);
                DiamondShape::whereKey($shape->id)->lockForUpdate()->firstOrFail();
                $shape->weights()->syncWithoutDetaching($weights);
            }
        });
    }
}
