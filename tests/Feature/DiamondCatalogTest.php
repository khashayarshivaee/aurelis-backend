<?php

namespace Tests\Feature;

use App\Models\DiamondShape;
use App\Models\DiamondWeight;
use App\Models\User;
use Database\Seeders\DiamondCatalogSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class DiamondCatalogTest extends TestCase
{
    use RefreshDatabase;

    private const SHAPES = '/api/v1/jewellery/diamond-shapes';

    private const WEIGHTS = '/api/v1/jewellery/diamond-weights';

    private function admin(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
    }

    public function test_admin_only(): void
    {
        $shape = DiamondShape::factory()->create();
        $weight = DiamondWeight::factory()->create();
        foreach ([401, 403, 403] as $index => $status) {
            if ($index === 1) {
                $this->actingAs(User::factory()->create());
            }
            if ($index === 2) {
                $this->actingAs(User::factory()->create(['role' => 'administrator', 'is_active' => false]));
            }
            foreach ([self::SHAPES, self::WEIGHTS] as $url) {
                $this->getJson($url)->assertStatus($status);
                $this->postJson($url)->assertStatus($status);
            }
            $this->patchJson(self::SHAPES.'/'.$shape->id)->assertStatus($status);
            $this->patchJson(self::WEIGHTS.'/'.$weight->id)->assertStatus($status);
            $this->getJson(self::SHAPES.'/'.$shape->id.'/weights')->assertStatus($status);
            $this->putJson(self::SHAPES.'/'.$shape->id.'/weights')->assertStatus($status);
        }
    }

    public function test_seed_order_exact_decimals_and_preserved_choices(): void
    {
        $this->admin();
        $this->seed(DiamondCatalogSeeder::class);
        $shapes = $this->getJson(self::SHAPES)->assertOk()->assertHeaderContains('Cache-Control', 'no-store')->json('data');
        $this->assertSame(['Round', 'Pear', 'Marquise', 'Oval', 'Cushion', 'Emerald'], array_column($shapes, 'name'));
        $this->assertSame(['round', 'pear', 'marquise', 'oval', 'cushion', 'emerald'], array_column($shapes, 'slug'));
        $weights = $this->getJson(self::WEIGHTS)->assertOk()->json('data');
        $this->assertSame([10, 15, 20, 25, 30, 40, 50, 70, 80, 90, 100], array_column($weights, 'carat_hundredths'));
        $this->assertSame(['0.10', '0.15', '0.20', '0.25', '0.30', '0.40', '0.50', '0.70', '0.80', '0.90', '1.00'], array_column($weights, 'carat'));
        $this->assertDatabaseCount('diamond_shape_weights', 66);
        $shape = DiamondShape::findOrFail($shapes[0]['id']);
        $weight = DiamondWeight::findOrFail($weights[0]['id']);
        $shape->update(['name' => 'Custom', 'is_active' => false]);
        $weight->update(['sort_order' => 90, 'is_active' => false]);
        $shape->weights()->updateExistingPivot($weight->id, ['is_active' => false]);
        $shape->weights()->detach($weights[1]['id']);
        $this->seed(DiamondCatalogSeeder::class);
        $this->seed(DiamondCatalogSeeder::class);
        $this->assertDatabaseCount('diamond_shape_weights', 66);
        $this->assertDatabaseCount('diamond_shapes', 6);
        $this->assertDatabaseCount('diamond_weights', 11);
        $this->assertSame('Custom', $shape->refresh()->name);
        $this->assertFalse($shape->is_active);
        $this->assertSame(90, $weight->refresh()->sort_order);
        $this->assertFalse($weight->is_active);
        $this->getJson(self::SHAPES.'/'.$shape->id.'/weights')->assertJsonCount(11, 'data')->assertJsonPath('data.10.combination_active', false)->assertJsonPath('data.10.is_active', false);
    }

    public function test_catalog_writes_and_validation(): void
    {
        $this->admin();
        $shape = ['name' => 'Heart', 'slug' => 'heart', 'icon_key' => 'heart_1'];
        $id = $this->postJson(self::SHAPES, $shape)->assertCreated()->assertHeaderContains('Cache-Control', 'no-store')->json('data.id');
        $this->postJson(self::SHAPES, $shape)->assertUnprocessable();
        $this->patchJson(self::SHAPES.'/'.$id, ['slug' => 'other'])->assertUnprocessable();
        $this->patchJson(self::SHAPES.'/'.$id, ['is_active' => false, 'icon_key' => null])->assertOk();
        $this->getJson(self::SHAPES)->assertJsonPath('data.0.is_active', false);
        $this->patchJson(self::SHAPES.'/'.$id, ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);
        $this->deleteJson(self::SHAPES.'/'.$id)->assertStatus(405);
        foreach ([0, -1, 1.5, '10', true] as $value) {
            $this->postJson(self::WEIGHTS, ['carat_hundredths' => $value])->assertUnprocessable();
        }
        $id = $this->postJson(self::WEIGHTS, ['carat_hundredths' => 101])->assertCreated()->assertJsonPath('data.carat', '1.01')->json('data.id');
        $this->postJson(self::WEIGHTS, ['carat_hundredths' => 101])->assertUnprocessable();
        $this->patchJson(self::WEIGHTS.'/'.$id, ['is_active' => false, 'carat_hundredths' => 101])->assertOk();
        $this->getJson(self::WEIGHTS)->assertJsonPath('data.0.is_active', false);
        $this->patchJson(self::WEIGHTS.'/'.$id, ['is_active' => 1])->assertUnprocessable();
        $this->patchJson(self::WEIGHTS.'/'.$id, ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);
        $this->patchJson(self::WEIGHTS.'/'.$id, ['stock' => 1])->assertUnprocessable();
    }

    public function test_configuration_is_independent_and_preserves_links(): void
    {
        $this->admin();
        $this->seed(DiamondCatalogSeeder::class);
        $shape = DiamondShape::where('slug', 'round')->firstOrFail();
        $other = DiamondShape::where('slug', 'pear')->firstOrFail();
        $id = DiamondWeight::where('carat_hundredths', 10)->sole()->id;
        $url = self::SHAPES.'/'.$shape->id.'/weights';
        foreach ([[$id, $id], [99999], ['1'], [null]] as $ids) {
            $this->putJson($url, ['weight_ids' => $ids])->assertUnprocessable();
        }
        $this->putJson($url, ['weight_ids' => []])->assertOk()->assertJsonPath('data.0.combination_active', false);
        $this->putJson($url, ['weight_ids' => [$id]])->assertOk()->assertJsonPath('data.0.combination_active', true)->assertJsonPath('data.1.combination_active', false);
        $this->getJson(self::SHAPES.'/'.$other->id.'/weights')->assertJsonPath('data.1.combination_active', true);
        $this->assertDatabaseCount('diamond_shape_weights', 66);
        $this->expectException(QueryException::class);
        $shape->delete();
    }

    public function test_database_rejects_duplicate_links_and_nonpositive_weights(): void
    {
        $shape = DiamondShape::factory()->create();
        $weight = DiamondWeight::factory()->create();
        $shape->weights()->attach($weight);
        try {
            $shape->weights()->attach($weight);
            $this->fail('Expected duplicate link rejection');
        } catch (QueryException $e) {
            $this->assertStringContainsString('UNIQUE constraint failed', $e->getMessage());
        }
        $this->expectException(QueryException::class);
        $weight->update(['carat_hundredths' => 0]);
    }

    public function test_failed_configuration_rolls_back_new_links(): void
    {
        $this->admin();
        $shape = DiamondShape::factory()->create();
        $old = DiamondWeight::factory()->create();
        $new = DiamondWeight::factory()->create();
        $shape->weights()->attach($old);
        DB::statement("CREATE TRIGGER reject_change BEFORE UPDATE ON diamond_shape_weights BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        $this->withoutExceptionHandling();
        try {
            $this->putJson(self::SHAPES.'/'.$shape->id.'/weights', ['weight_ids' => [$new->id]]);
            $this->fail('Expected database failure');
        } catch (QueryException $e) {
            $this->assertStringContainsString('rejected', $e->getMessage());
        }
        $this->assertDatabaseCount('diamond_shape_weights', 1);
        $this->assertSame($old->id, $shape->weights()->sole()->id);
    }

    public function test_catalog_migration_rolls_back_and_reapplies(): void
    {
        $migration = require database_path('migrations/2026_12_30_065143_create_diamond_catalog_tables.php');
        $migration->down();
        foreach (['diamond_shape_weights', 'diamond_weights', 'diamond_shapes'] as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
        $migration->up();
        $this->seed(DiamondCatalogSeeder::class);
        $this->assertDatabaseCount('diamond_shape_weights', 66);
    }
}
